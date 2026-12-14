<?php

declare(strict_types=1);

namespace App\Company\Application;

use App\Company\Entity\User;
use App\Company\Security\AccessLevel;
use App\Company\Service\InviteTokenService;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class PartnerAccessAction
{
    public function __construct(private Connection $db, private InviteTokenService $tokens)
    {
    }

    public function invite(string $partner, string $kind, string $email, ?string $suggestion = null): string
    {
        return $this->db->transactional(function () use ($partner, $kind, $email, $suggestion): string {
            $this->lockPartner($partner);
            $address = mb_strtolower(trim($email));
            $this->require(\in_array($kind, ['client', 'team'], true) && false !== filter_var($address, \FILTER_VALIDATE_EMAIL));
            $this->require(!$this->db->fetchOne('SELECT 1 FROM "user" WHERE id=? AND email=?', [$partner, $address]));
            $token = $this->tokens->generatePlainToken();
            $this->db->executeStatement('DELETE FROM partner_invite WHERE partner_id=? AND email=? AND kind=?', [$partner, $address, $kind]);
            $this->db->executeStatement("INSERT INTO partner_invite VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP + INTERVAL '7 days', ?)", [$this->tokens->hashToken($token), $partner, $address, $kind, $suggestion]);
            $this->log($partner, $partner, 'invite_'.$kind);

            return $token;
        });
    }

    /** @param array<string,string> $permissions */
    public function accept(User $actor, string $token, array $permissions, ?\DateTimeImmutable $until = null): void
    {
        $this->acceptInbox($actor, $this->tokens->hashToken($token), $permissions, $until);
    }

    /** @param array<string,string> $permissions */
    public function acceptInbox(User $actor, string $digest, array $permissions, ?\DateTimeImmutable $until): void
    {
        $this->db->transactional(function () use ($actor, $digest, $permissions, $until): void {
            $id = (string) $actor->getId();
            $invite = $this->db->fetchAssociative('SELECT partner_id, kind FROM partner_invite WHERE digest=? AND email=? AND expires_at>clock_timestamp()', [$digest, mb_strtolower((string) $actor->getEmail())]);
            if (!$invite || $invite['partner_id'] === $id) {
                throw new AccessDeniedException();
            }
            $partner = $invite['partner_id'];
            if ('team' === $invite['kind']) {
                $this->lockPartner($partner);
            } else {
                $this->lockParties($id, $partner);
            }
            $this->require(1 === $this->db->executeStatement('DELETE FROM partner_invite WHERE digest=? AND expires_at>clock_timestamp()', [$digest]));
            if ('team' === $invite['kind']) {
                $this->require([] === $permissions);
                $this->db->executeStatement('INSERT INTO account_member VALUES (?, ?) ON CONFLICT DO NOTHING', [$partner, $id]);
                $this->log($id, $partner, 'join', employee: $id);

                return;
            }
            $this->connect($id, $partner, $permissions, $until);
        });
    }

    /** @param array<string,string> $permissions */
    public function propose(string $client, string $address, array $permissions, ?\DateTimeImmutable $until): void
    {
        $this->db->transactional(function () use ($client, $address, $permissions, $until): void {
            $email = User::normalizeEmail(trim($address));
            $partner = $this->db->fetchOne('SELECT id FROM "user" WHERE email=?', [$email]);
            $this->require(is_string($partner));
            $this->lockParties($client, $partner);
            $this->validatePermissions($client, $permissions, $until);
            $this->require(!$this->db->fetchOne('SELECT 1 FROM partner_contract WHERE client_id=? AND (expires_at IS NULL OR expires_at>clock_timestamp())', [$client]));
            $this->db->executeStatement('DELETE FROM partner_proposal WHERE client_id=? AND expires_at<=clock_timestamp()', [$client]);
            $created = $this->db->executeStatement(<<<'SQL'
                INSERT INTO partner_proposal (id,client_id,partner_id,client_email,partner_email,permissions,valid_until,expires_at)
                SELECT ?,c.id,p.id,c.email,p.email,?,CAST(? AS timestamptz),least(clock_timestamp()+interval '7 days',CAST(? AS timestamptz))
                FROM "user" c CROSS JOIN "user" p WHERE c.id=? AND p.id=? AND p.email=?
                ON CONFLICT (client_id) DO NOTHING
                SQL, [Uuid::uuid7()->toString(), json_encode($permissions, \JSON_THROW_ON_ERROR), $until?->format(\DATE_ATOM), $until?->format(\DATE_ATOM), $client, $partner, $email]);
            $this->require(1 === $created);
            $this->log($client, $partner, 'propose', $client);
        });
    }

    public function decide(string $actor, string $id, string $decision): void
    {
        $this->require(Uuid::isValid($id) && in_array($decision, ['approve', 'reject', 'withdraw'], true));
        $this->db->transactional(function () use ($actor, $id, $decision): void {
            $row = $this->db->fetchAssociative('SELECT * FROM partner_proposal WHERE id=?', [$id]);
            $this->require(false !== $row);
            $partner = $row['partner_id'];
            $client = $row['client_id'];
            $this->require($actor === ('withdraw' === $decision ? $client : $partner));
            if ('withdraw' !== $decision) {
                $this->lockParties($client, $partner);
            }
            $this->require(1 === $this->db->executeStatement('DELETE FROM partner_proposal WHERE id=? AND expires_at>clock_timestamp()', [$id]));
            if ('approve' === $decision) {
                $this->require(2 === count($this->db->fetchFirstColumn('SELECT id FROM "user" WHERE (id=? AND email=?) OR (id=? AND email=?) ORDER BY id FOR SHARE', [$partner, $row['partner_email'], $client, $row['client_email']])));
                $this->connect($client, $partner, json_decode($row['permissions'], true, 512, \JSON_THROW_ON_ERROR), $row['valid_until'] ? new \DateTimeImmutable($row['valid_until']) : null);
            }
            $this->log($actor, $partner, $decision, $client);
        });
    }

    private function lockParties(string $client, string $partner): void
    {
        $accounts = $this->db->fetchAllKeyValue('SELECT owner_id,outsourcer FROM owner_account WHERE owner_id IN (?,?) ORDER BY owner_id FOR UPDATE', [$client, $partner]);
        $this->require(2 === count($accounts) && $accounts[$partner]);
    }

    /** @param array<string,string> $permissions */
    private function validatePermissions(string $client, array $permissions, ?\DateTimeImmutable $until): void
    {
        $this->require([] !== $permissions && (!$until || $until > new \DateTimeImmutable()));
        foreach ($permissions as $company => $permission) {
            $this->require(Uuid::isValid((string) $company) && in_array($permission, ['read', 'write'], true));
        }
        $owned = $this->db->fetchFirstColumn('SELECT id FROM companies WHERE id IN (?) AND account_id=? AND user_id=? AND deletion_requested_at IS NULL ORDER BY id FOR SHARE', [array_keys($permissions), $client, $client], [\Doctrine\DBAL\ArrayParameterType::STRING]);
        $this->require(count($owned) === count($permissions));
    }

    /** @param array<string,string> $permissions */
    private function connect(string $id, string $partner, array $permissions, ?\DateTimeImmutable $until): void
    {
        $this->validatePermissions($id, $permissions, $until);
        $this->db->delete('partner_proposal', ['client_id' => $id]);
        $this->db->executeStatement(<<<'SQL'
            DELETE FROM partner_invite WHERE partner_id=? AND kind='client' AND email=(SELECT email FROM "user" WHERE id=?)
            SQL, [$partner, $id]);
        $previous = $this->db->fetchOne('DELETE FROM partner_contract WHERE client_id=? AND expires_at<=clock_timestamp() RETURNING partner_id', [$id]);
        if (false !== $previous) {
            $this->log($id, $previous, 'expire', $id);
        }
        $this->require(1 === $this->db->executeStatement('INSERT INTO partner_contract (consent_id,client_id,partner_id,suspended,expires_at) VALUES (?, ?, ?, FALSE, CAST(? AS timestamptz)) ON CONFLICT DO NOTHING', [Uuid::uuid7()->toString(), $id, $partner, $until?->format(\DATE_ATOM)]));
        foreach ($permissions as $company => $permission) {
            $this->db->insert('partner_scope', ['id' => Uuid::uuid7()->toString(), 'client_id' => $id, 'company_id' => $company, 'permission' => $permission]);
            $this->log($id, $partner, 'allow_'.$permission, $id, $company);
        }
    }

    public function assign(string $partner, string $scope, string $employee, string $permission): void
    {
        $this->db->transactional(function () use ($partner, $scope, $employee, $permission): void {
            $this->lockPartner($partner);
            $row = $this->db->fetchAssociative('SELECT s.client_id, s.company_id, s.permission FROM partner_scope s JOIN partner_contract c USING(client_id) WHERE s.id=? AND c.partner_id=? AND NOT c.suspended AND (c.expires_at IS NULL OR c.expires_at>clock_timestamp()) FOR UPDATE', [$scope, $partner]);
            $level = AccessLevel::tryFrom($permission);
            $this->require($row && $level && AccessLevel::from($row['permission'])->atLeast($level));
            $this->require($partner === $employee || $this->db->fetchOne('SELECT 1 FROM account_member WHERE account_id=? AND user_id=?', [$partner, $employee]));
            $this->db->delete('partner_assignment', ['scope_id' => $scope, 'employee_id' => $employee]);
            if (AccessLevel::NONE !== $level) {
                $this->db->insert('partner_assignment', ['scope_id' => $scope, 'employee_id' => $employee, 'permission' => $permission]);
            }
            $this->log($partner, $partner, 'assign_'.$permission, $row['client_id'], $row['company_id'], $employee);
        });
    }

    public function restrict(string $client, string $scope, string $permission): void
    {
        $this->db->transactional(function () use ($client, $scope, $permission): void {
            $row = $this->db->fetchAssociative('SELECT s.company_id, c.partner_id FROM partner_scope s JOIN partner_contract c USING(client_id) WHERE s.client_id=? AND s.id=? FOR UPDATE', [$client, $scope]);
            $this->require(false !== $row && \in_array($permission, ['read', 'none'], true));
            if ('none' === $permission) {
                $this->db->delete('partner_scope', ['id' => $scope]);
            } else {
                $this->db->update('partner_scope', ['permission' => 'read'], ['id' => $scope]);
                $this->db->update('partner_assignment', ['permission' => 'read'], ['scope_id' => $scope]);
            }
            $this->log($client, $row['partner_id'], 'limit_'.$permission, $client, $row['company_id']);
        });
    }

    public function dismiss(string $partner, string $employee): void
    {
        $this->db->transactional(function () use ($partner, $employee): void {
            $this->lockPartner($partner);
            $this->require(1 === $this->db->delete('account_member', ['account_id' => $partner, 'user_id' => $employee]));
            $this->db->executeStatement('UPDATE partner_contract c SET version=version+1 WHERE partner_id=? AND EXISTS(SELECT 1 FROM partner_scope s JOIN partner_assignment a ON a.scope_id=s.id WHERE s.client_id=c.client_id AND a.employee_id=?)', [$partner, $employee]);
            $this->db->executeStatement('DELETE FROM partner_assignment a USING partner_scope s, partner_contract c WHERE a.scope_id=s.id AND s.client_id=c.client_id AND c.partner_id=? AND a.employee_id=?', [$partner, $employee]);
            $this->db->executeStatement('DELETE FROM partner_invite WHERE partner_id=? AND kind=\'team\' AND email=(SELECT lower(email) FROM "user" WHERE id=?)', [$partner, $employee]);
            $this->log($partner, $partner, 'dismiss', employee: $employee);
        });
    }

    public function revoke(string $client, string $operation, string $consent): void
    {
        $this->db->transactional(function () use ($client, $operation, $consent): void {
            $this->require(\in_array($operation, ['revoke', 'pause', 'resume'], true));
            $partner = $this->db->fetchOne('SELECT partner_id FROM partner_contract WHERE client_id=? AND consent_id=? FOR UPDATE', [$client, $consent]);
            $this->require((bool) $partner);
            if ('revoke' === $operation) {
                $this->db->delete('partner_contract', ['client_id' => $client]);
            } else {
                $this->db->executeStatement('UPDATE partner_contract SET suspended=? WHERE client_id=?', [(int) ('pause' === $operation), $client]);
            }
            $this->log($client, $partner, $operation, $client);
        });
    }

    public function decline(User $actor, string $token): void
    {
        $this->declineInbox($actor, $this->tokens->hashToken($token));
    }

    public function declineInbox(User $actor, string $digest): void
    {
        $this->db->transactional(function () use ($actor, $digest): void {
            $partner = $this->db->fetchOne('DELETE FROM partner_invite WHERE digest=? AND email=? AND expires_at>clock_timestamp() RETURNING partner_id', [$digest, User::normalizeEmail((string) $actor->getEmail())]);
            $this->require(false !== $partner);
            $this->log((string) $actor->getId(), $partner, 'decline');
        });
    }

    public function cancel(string $partner, string $digest): void
    {
        $this->db->transactional(function () use ($partner, $digest): void {
            $this->lockPartner($partner);
            $this->require(1 === $this->db->delete('partner_invite', ['partner_id' => $partner, 'digest' => $digest]));
            $this->log($partner, $partner, 'cancel');
        });
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    private function current(array $input, string $actor, bool $manager): array
    {
        $consent = $input['consent'] ?? null;
        $this->require(is_string($consent) && Uuid::isValid($consent));
        $column = $manager ? 'partner_id' : 'client_id';
        $row = $this->db->fetchAssociative("SELECT *,coalesce(expires_at<=clock_timestamp(),false) AS expired FROM partner_contract WHERE consent_id=? AND $column=? FOR UPDATE", [$consent, $actor]);
        $this->require(false !== $row);
        if (($input['version'] ?? null) !== $row['version']) {
            throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException();
        }

        return $row;
    }

    /** @param array<mixed> $changes */
    public function batch(string $partner, array $changes): void
    {
        $this->db->transactional(function () use ($partner, $changes): void {
            $this->lockPartner($partner);
            $this->require([] !== $changes && count($changes) <= 500);
            $seen = [];
            foreach ($changes as $change) {
                $this->require(is_array($change));
                $row = $this->current($change, $partner, true);
                $scope = $change['scope'] ?? null;
                $employee = $change['employee'] ?? null;
                $level = $change['permission'] ?? null;
                $this->require(is_string($scope) && Uuid::isValid($scope) && is_string($employee) && Uuid::isValid($employee) && is_string($level));
                $this->require((bool) $this->db->fetchOne('SELECT 1 FROM partner_scope s JOIN companies co ON co.id=s.company_id AND co.account_id=s.client_id AND co.user_id=s.client_id AND co.deletion_requested_at IS NULL WHERE s.id=? AND s.client_id=? FOR SHARE OF co', [$scope, $row['client_id']]));
                $this->assign($partner, $scope, $employee, $level);
                $seen[$row['client_id']] = true;
            }
            foreach (array_keys($seen) as $id) {
                $this->db->executeStatement('UPDATE partner_contract SET version=version+1 WHERE client_id=?', [$id]);
            }
        });
    }

    /** @param array<string,mixed> $input
     * @param array<string,string> $permissions */
    public function change(string $actor, string $operation, array $input, array $permissions, ?\DateTimeImmutable $until): void
    {
        $this->db->transactional(function () use ($actor, $operation, $input, $permissions, $until): void {
            $manager = in_array($operation, ['terminate', 'request'], true);
            if ($manager) {
                $this->lockPartner($actor);
            }
            $row = $this->current($input, $actor, $manager);
            $client = $row['client_id'];
            $partner = $row['partner_id'];
            if ('terminate' === $operation) {
                $this->db->delete('partner_contract', ['client_id' => $client]);
                $this->log($actor, $partner, 'terminate', $client);

                return;
            }
            if ('request' === $operation) {
                $this->log($actor, $partner, 'request', $client);

                return;
            }
            if ('update' !== $operation) {
                $this->revoke($actor, $operation, $row['consent_id']);
                $this->db->executeStatement('UPDATE partner_contract SET version=version+1 WHERE client_id=?', [$actor]);

                return;
            }
            $this->require(!$row['expired'] && $permissions && (!$until || $until > new \DateTimeImmutable()));
            $old = $this->db->fetchAllAssociativeIndexed('SELECT company_id,id,permission FROM partner_scope WHERE client_id=? FOR UPDATE', [$client]);
            foreach ($old as $company => $scope) {
                if (!isset($permissions[$company])) {
                    $this->restrict($actor, $scope['id'], 'none');
                }
            }
            foreach ($permissions as $company => $level) {
                $this->require(Uuid::isValid((string) $company) && in_array($level, ['read', 'write'], true));
                $this->require((bool) $this->db->fetchOne('SELECT id FROM companies WHERE id=? AND user_id=? AND account_id=? AND deletion_requested_at IS NULL FOR SHARE', [$company, $actor, $actor]));
                if (!isset($old[$company])) {
                    $this->db->insert('partner_scope', ['id' => Uuid::uuid7()->toString(), 'client_id' => $actor, 'company_id' => $company, 'permission' => $level]);
                } elseif ($level === $old[$company]['permission']) {
                    continue;
                } elseif ('read' === $level) {
                    $this->restrict($actor, $old[$company]['id'], 'read');
                    continue;
                } else {
                    $this->db->update('partner_scope', ['permission' => 'write'], ['id' => $old[$company]['id']]);
                }
                $this->log($actor, $partner, 'allow_'.$level, $client, $company);
            }
            $this->log($actor, $partner, 'consent_update', $client);
            $this->db->executeStatement('UPDATE partner_contract SET version=version+1,consent_id=?,expires_at=CAST(? AS timestamptz) WHERE client_id=?', [Uuid::uuid7()->toString(), $until?->format(\DATE_ATOM), $actor]);
        });
    }

    private function lockPartner(string $partner): void
    {
        $this->require((bool) $this->db->fetchOne('SELECT owner_id FROM owner_account WHERE owner_id=? AND outsourcer FOR UPDATE', [$partner]));
    }

    /** @phpstan-assert true $valid */
    private function require(bool $valid): void
    {
        if (!$valid) {
            throw new AccessDeniedException();
        }
    }

    private function log(string $actor, string $partner, string $event, ?string $client = null, ?string $company = null, ?string $employee = null): void
    {
        $this->db->executeStatement('INSERT INTO partner_history VALUES (?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)', [Uuid::uuid7()->toString(), $actor, $partner, $client, $company, $employee, $event]);
    }
}

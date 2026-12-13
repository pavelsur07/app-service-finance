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

    public function invite(string $partner, string $kind, string $email): string
    {
        return $this->db->transactional(function () use ($partner, $kind, $email): string {
            $this->lockPartner($partner);
            $address = mb_strtolower(trim($email));
            $this->require(\in_array($kind, ['client', 'team'], true) && false !== filter_var($address, \FILTER_VALIDATE_EMAIL));
            $token = $this->tokens->generatePlainToken();
            $this->db->executeStatement('DELETE FROM partner_invite WHERE partner_id=? AND email=? AND kind=?', [$partner, $address, $kind]);
            $this->db->executeStatement("INSERT INTO partner_invite VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP + INTERVAL '7 days')", [$this->tokens->hashToken($token), $partner, $address, $kind]);
            $this->log($partner, $partner, 'invite_'.$kind);

            return $token;
        });
    }

    /** @param array<string,string> $permissions */
    public function accept(User $actor, string $token, array $permissions, ?\DateTimeImmutable $until = null): void
    {
        $this->db->transactional(function () use ($actor, $token, $permissions, $until): void {
            $id = (string) $actor->getId();
            $digest = $this->tokens->hashToken($token);
            $invite = $this->db->fetchAssociative('SELECT partner_id, kind FROM partner_invite WHERE digest=? AND email=? AND expires_at>clock_timestamp()', [$digest, mb_strtolower((string) $actor->getEmail())]);
            if (!$invite || $invite['partner_id'] === $id) {
                throw new AccessDeniedException();
            }
            $partner = $invite['partner_id'];
            $this->lockPartner($partner);
            $this->require(1 === $this->db->executeStatement('DELETE FROM partner_invite WHERE digest=? AND expires_at>clock_timestamp()', [$digest]));
            if ('team' === $invite['kind']) {
                $this->require([] === $permissions);
                $this->db->executeStatement('INSERT INTO account_member VALUES (?, ?) ON CONFLICT DO NOTHING', [$partner, $id]);
                $this->log($id, $partner, 'join', employee: $id);

                return;
            }
            $this->require([] !== $permissions && (null === $until || $until > new \DateTimeImmutable()));
            $this->require((bool) $this->db->fetchOne('SELECT owner_id FROM owner_account WHERE owner_id=? FOR UPDATE', [$id]));
            $previous = $this->db->fetchOne('DELETE FROM partner_contract WHERE client_id=? AND expires_at<=clock_timestamp() RETURNING partner_id', [$id]);
            if (false !== $previous) {
                $this->log($id, $previous, 'expire', $id);
            }
            $this->require(1 === $this->db->executeStatement('INSERT INTO partner_contract (consent_id,client_id,partner_id,suspended,expires_at) VALUES (?, ?, ?, FALSE, CAST(? AS timestamptz)) ON CONFLICT DO NOTHING', [Uuid::uuid7()->toString(), $id, $partner, $until?->format(\DATE_ATOM)]));
            foreach ($permissions as $company => $permission) {
                $this->require(Uuid::isValid((string) $company) && \in_array($permission, ['read', 'write'], true));
                $this->require((bool) $this->db->fetchOne('SELECT id FROM companies WHERE id=? AND account_id=? AND user_id=? AND deletion_requested_at IS NULL FOR SHARE', [$company, $id, $id]));
                $this->db->insert('partner_scope', ['id' => Uuid::uuid7()->toString(), 'client_id' => $id, 'company_id' => $company, 'permission' => $permission]);
                $this->log($id, $partner, 'allow_'.$permission, $id, $company);
            }
        });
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

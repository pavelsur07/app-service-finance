<?php

declare(strict_types=1);

namespace App\Company\Facade;

use App\Company\Security\AccessLevel;
use Doctrine\DBAL\Connection;

final readonly class PartnerAccessFacade implements PartnerAccessFacadeInterface
{
    private const ASSIGNED = <<<'SQL'
            FROM partner_scope s
            JOIN partner_contract c USING(client_id)
            JOIN owner_account p ON p.owner_id=c.partner_id AND p.outsourcer
            JOIN companies co ON co.id=s.company_id AND co.account_id=c.client_id AND co.user_id=c.client_id
            JOIN partner_assignment a ON a.scope_id=s.id
            WHERE a.employee_id=?
              AND co.deletion_requested_at IS NULL AND NOT c.suspended
              AND (c.expires_at IS NULL OR c.expires_at>clock_timestamp())
              AND (a.employee_id=p.owner_id OR EXISTS (SELECT 1 FROM account_member m WHERE m.account_id=p.owner_id AND m.user_id=a.employee_id))
            SQL;

    /** @return list<array{scope:string,company:string,name:string,client:string}> */
    public function choices(string $userId): array
    {
        if (!$this->enabled) {
            return [];
        }

        $assigned = self::ASSIGNED;
        /** @var list<array{scope:string,company:string,name:string,client:string}> $rows */
        $rows = $this->db->fetchAllAssociative(<<<SQL
            WITH assigned AS (SELECT s.id,s.company_id,co.name,c.client_id $assigned)
            SELECT x.id AS scope,x.company_id AS company,x.name,coalesce(o.display_name,u.email) AS client
            FROM assigned x JOIN owner_account o ON o.owner_id=x.client_id JOIN "user" u ON u.id=o.owner_id
            ORDER BY client,x.name,x.company_id
            SQL, [$userId]);

        return $rows;
    }

    public function __construct(private Connection $db,
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire('%env(bool:PARTNER_ACCESS_ENABLED)%')]
        public bool $enabled,
    ) {
    }

    public function clientName(string $companyId): string
    {
        $label = $this->db->fetchOne('SELECT coalesce(a.display_name,u.email) FROM companies c JOIN owner_account a ON a.owner_id=c.account_id JOIN "user" u ON u.id=a.owner_id WHERE c.id=? AND c.user_id=a.owner_id', [$companyId]);
        if (!$label) {
            throw new \Symfony\Component\Security\Core\Exception\AccessDeniedException();
        }

        return $label;
    }

    public function recordEntry(string $actor, string $companyId, string $scope): void
    {
        $this->db->executeStatement('INSERT INTO partner_history (id,actor_id,partner_id,client_id,company_id,event,recorded_at) SELECT ?,?,c.partner_id,c.client_id,s.company_id,?,CURRENT_TIMESTAMP FROM partner_scope s JOIN partner_contract c USING(client_id) WHERE s.id=? AND s.company_id=?', [\Ramsey\Uuid\Uuid::uuid7()->toString(), $actor, 'cash_entry', $scope, $companyId]);
    }

    /** @phpstan-impure */
    public function level(string $userId, string $companyId, string $scopeId, bool $lock = false): AccessLevel
    {
        if (!$this->enabled) {
            return AccessLevel::NONE;
        }
        if ($lock && !$this->db->isTransactionActive()) {
            throw new \LogicException('Для блокировки нужна транзакция.');
        }
        $row = $this->db->fetchAssociative('SELECT s.permission AS ceiling, a.permission '.self::ASSIGNED.' AND s.company_id=? AND s.id=?'.($lock ? ' FOR UPDATE OF a FOR SHARE OF p, c, s, co' : ''), [$userId, $companyId, $scopeId]);
        if (!$row) {
            return AccessLevel::NONE;
        }
        $ceiling = AccessLevel::from($row['ceiling']);
        $assigned = AccessLevel::from($row['permission']);

        return $ceiling->atLeast($assigned) ? $assigned : $ceiling;
    }
}

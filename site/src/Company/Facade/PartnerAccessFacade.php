<?php

declare(strict_types=1);

namespace App\Company\Facade;

use App\Company\Security\AccessLevel;
use Doctrine\DBAL\Connection;

final readonly class PartnerAccessFacade implements PartnerAccessFacadeInterface
{
    public function __construct(private Connection $db)
    {
    }

    /** @phpstan-impure */
    public function level(string $userId, string $companyId, string $scopeId, bool $lock = false): AccessLevel
    {
        if ($lock && !$this->db->isTransactionActive()) {
            throw new \LogicException('Для блокировки нужна транзакция.');
        }
        $row = $this->db->fetchAssociative(<<<'SQL'
            SELECT s.permission AS ceiling, a.permission
            FROM partner_scope s
            JOIN partner_contract c USING(client_id)
            JOIN owner_account p ON p.owner_id=c.partner_id AND p.outsourcer
            JOIN companies co ON co.id=s.company_id AND co.account_id=c.client_id AND co.user_id=c.client_id
            JOIN partner_assignment a ON a.scope_id=s.id
            WHERE a.employee_id=? AND s.company_id=? AND s.id=?
              AND co.deletion_requested_at IS NULL AND NOT c.suspended
              AND (c.expires_at IS NULL OR c.expires_at>clock_timestamp())
              AND (a.employee_id=p.owner_id OR EXISTS (SELECT 1 FROM account_member m WHERE m.account_id=p.owner_id AND m.user_id=a.employee_id))
            SQL.($lock ? ' FOR UPDATE OF p, c, s, a, co' : ''), [$userId, $companyId, $scopeId]);
        if (!$row) {
            return AccessLevel::NONE;
        }
        $ceiling = AccessLevel::from($row['ceiling']);
        $assigned = AccessLevel::from($row['permission']);

        return $ceiling->atLeast($assigned) ? $assigned : $ceiling;
    }
}

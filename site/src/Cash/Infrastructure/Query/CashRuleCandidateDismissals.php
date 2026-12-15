<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Query;

use Doctrine\DBAL\Connection;

final readonly class CashRuleCandidateDismissals
{
    public function __construct(private Connection $db)
    {
    }

    /** @return array<string, true> */
    public function keys(string $companyId): array
    {
        return array_fill_keys($this->db->fetchFirstColumn(
            'SELECT candidate_key FROM cash_rule_candidate_dismissal WHERE company_id = ?', [$companyId],
        ), true);
    }

    public function has(string $companyId, string $key): bool
    {
        return false !== $this->db->fetchOne(
            'SELECT 1 FROM cash_rule_candidate_dismissal WHERE company_id = ? AND candidate_key = ?', [$companyId, $key],
        );
    }

    public function dismiss(string $companyId, string $key, string $actorUserId): void
    {
        $this->db->executeStatement(
            'INSERT INTO cash_rule_candidate_dismissal (company_id, candidate_key, actor_user_id, dismissed_at)
             VALUES (?, ?, ?, CURRENT_TIMESTAMP) ON CONFLICT (company_id, candidate_key) DO NOTHING',
            [$companyId, $key, $actorUserId],
        );
    }
}

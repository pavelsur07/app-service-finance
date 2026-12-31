<?php

declare(strict_types=1);

namespace App\OneC\Infrastructure\Query;

use Doctrine\DBAL\Connection;

final readonly class ExchangeQuery
{
    public const OVERDUE = <<<'SQL'
        c.status IN ('connected', 'error') AND o.present AND o.export_allowed AND e.enabled_at IS NOT NULL
        AND GREATEST(e.enabled_at, e.success_at) < clock_timestamp() - interval '24 hours'
        SQL;

    public function __construct(private Connection $db)
    {
    }

    /** @return list<array<string,mixed>> */
    public function statuses(string $companyId, string $connectionId): array
    {
        $condition = self::OVERDUE;

        return $this->db->fetchAllAssociative(<<<SQL
            SELECT e.organization_guid, e.kind, e.enabled_at IS NOT NULL AS enabled, ($condition) AS overdue,
                e.package_id, p.period_from, p.period_to, (e.result->>'success')::boolean AS success,
                to_char(e.success_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS success_at
            FROM onec_exchange e JOIN onec_connection c ON c.id = e.connection_id
            JOIN onec_organization o ON o.connection_id = c.id AND o.guid = e.organization_guid
            LEFT JOIN onec_package p ON p.connection_id = e.connection_id AND p.package_id = e.package_id AND p.part = 1
            WHERE c.company_id = ? AND c.id = ? ORDER BY e.organization_guid, e.kind
            SQL, [$companyId, $connectionId]);
    }
}

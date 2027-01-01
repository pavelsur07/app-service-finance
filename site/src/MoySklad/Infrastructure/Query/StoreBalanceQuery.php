<?php

declare(strict_types=1);

namespace App\MoySklad\Infrastructure\Query;

use Doctrine\DBAL\Connection;

/** Страница «Склады»: назначения, последняя оценка и итог проводки. Все запросы ограничены компанией и подключением. */
final readonly class StoreBalanceQuery
{
    public function __construct(private Connection $db)
    {
    }

    /** @return list<array{externalId: string, name: string, pathName: string, accountId: ?string, excluded: bool, quantity: ?string, amountMinor: ?string, unpriced: int, missing: int}> */
    public function stores(string $companyId, string $connectionId, ?string $snapshotId): array
    {
        $rows = $this->db->fetchAllAssociative('SELECT s.external_id, s.name, s.path_name, k.balance_account_id, COALESCE(k.excluded, FALSE) AS excluded,
                v.quantity::text AS quantity, v.amount_minor::text AS amount_minor, COALESCE(v.unpriced_positions, 0) AS unpriced, COALESCE(v.missing_positions, 0) AS missing
            FROM moysklad_stores s
            LEFT JOIN moysklad_store_balance_links k ON k.company_id = s.company_id AND k.connection_id = s.connection_id AND k.store_external_id = s.external_id
            LEFT JOIN moysklad_store_valuations v ON v.company_id = s.company_id AND v.snapshot_id = ? AND v.store_external_id = s.external_id
            WHERE s.company_id = ? AND s.connection_id = ? AND NOT s.archived
            ORDER BY s.path_name, s.name, s.external_id', [$snapshotId, $companyId, $connectionId]);

        return array_map(static fn (array $row): array => [
            'externalId' => (string) $row['external_id'], 'name' => (string) $row['name'], 'pathName' => (string) $row['path_name'],
            'accountId' => null === $row['balance_account_id'] ? null : (string) $row['balance_account_id'], 'excluded' => (bool) $row['excluded'],
            'quantity' => null === $row['quantity'] ? null : (string) $row['quantity'], 'amountMinor' => null === $row['amount_minor'] ? null : (string) $row['amount_minor'],
            'unpriced' => (int) $row['unpriced'], 'missing' => (int) $row['missing'],
        ], $rows);
    }

    /** @return array{snapshotId: string, date: string, status: string, errorReason: ?string, finishedAt: ?string}|null */
    public function latestRun(string $companyId, string $connectionId): ?array
    {
        $row = $this->db->fetchAssociative('SELECT r.snapshot_id, r.valuation_date, r.status, r.error_reason, r.finished_at FROM moysklad_store_balance_runs r
            JOIN moysklad_stock_snapshots s ON s.company_id = r.company_id AND s.connection_id = r.connection_id AND s.id = r.snapshot_id
            WHERE r.company_id = ? AND r.connection_id = ? ORDER BY s.started_at DESC, s.id DESC LIMIT 1', [$companyId, $connectionId]);

        return false === $row ? null : ['snapshotId' => (string) $row['snapshot_id'], 'date' => (string) $row['valuation_date'], 'status' => (string) $row['status'],
            'errorReason' => null === $row['error_reason'] ? null : (string) $row['error_reason'], 'finishedAt' => null === $row['finished_at'] ? null : (string) $row['finished_at']];
    }

    /**
     * Последняя оценённая версия — её суммы показываются, даже если более новый прогон упал.
     *
     * @return array{snapshotId: string, date: string}|null
     */
    public function latestValuedSnapshot(string $companyId, string $connectionId): ?array
    {
        $row = $this->db->fetchAssociative("SELECT r.snapshot_id, r.valuation_date FROM moysklad_store_balance_runs r
            JOIN moysklad_stock_snapshots s ON s.company_id = r.company_id AND s.connection_id = r.connection_id AND s.id = r.snapshot_id
            WHERE r.company_id = ? AND r.connection_id = ? AND r.status <> 'valuing' AND r.status <> 'failed'
            ORDER BY s.started_at DESC, s.id DESC LIMIT 1", [$companyId, $connectionId]);

        return false === $row ? null : ['snapshotId' => (string) $row['snapshot_id'], 'date' => (string) $row['valuation_date']];
    }

    /** @return array<string, array{date: string, targetMinor: string, status: string, reason: ?string}> счёт → итог последнего дня */
    public function latestPostings(string $companyId, string $connectionId): array
    {
        $result = [];
        foreach ($this->db->fetchAllAssociative('SELECT DISTINCT ON (balance_account_id) balance_account_id, valuation_date, target_minor::text AS target_minor, status, reason
            FROM moysklad_store_balance_postings WHERE company_id = ? AND connection_id = ? ORDER BY balance_account_id, valuation_date DESC', [$companyId, $connectionId]) as $row) {
            $result[(string) $row['balance_account_id']] = ['date' => (string) $row['valuation_date'], 'targetMinor' => (string) $row['target_minor'], 'status' => (string) $row['status'],
                'reason' => null === $row['reason'] ? null : (string) $row['reason']];
        }

        return $result;
    }

    /** @return array{enabled: bool, counterAccountId: ?string, actorUserId: string}|null */
    public function settings(string $companyId, string $connectionId): ?array
    {
        $row = $this->db->fetchAssociative('SELECT enabled, counter_account_id, actor_user_id FROM moysklad_store_balance_settings WHERE company_id = ? AND connection_id = ?', [$companyId, $connectionId]);

        return false === $row ? null : ['enabled' => (bool) $row['enabled'], 'counterAccountId' => null === $row['counter_account_id'] ? null : (string) $row['counter_account_id'], 'actorUserId' => (string) $row['actor_user_id']];
    }

    /** @return list<\App\MoySklad\Application\DTO\StoreSync> */
    public function sync(string $companyId, string $date): array
    {
        $rows = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT c.id,c.name,c.is_active,st.enabled,s.id AS snapshot,s.status AS state,
                ((s.started_at AT TIME ZONE 'UTC') AT TIME ZONE 'Europe/Moscow')::date AS date,
                r.status AS run,r.attempts,r.error_reason,
                s.completed_at >= (CURRENT_TIMESTAMP AT TIME ZONE 'UTC') - interval '2 days' AS recent,
                COALESCE(r.created_at,s.started_at) < (CURRENT_TIMESTAMP AT TIME ZONE 'UTC') - interval '30 minutes' AS stale,
                links.linked,links.missing,links.other_failures
            FROM moysklad_connections c
            LEFT JOIN moysklad_store_balance_settings st ON st.company_id=c.company_id AND st.connection_id=c.id
            LEFT JOIN LATERAL (
                SELECT id,status,started_at,completed_at FROM moysklad_stock_snapshots
                WHERE company_id=c.company_id AND connection_id=c.id AND started_at < ?
                ORDER BY started_at DESC,id DESC LIMIT 1
            ) s ON true
            LEFT JOIN moysklad_store_balance_runs r ON r.company_id=c.company_id AND r.connection_id=c.id AND r.snapshot_id=s.id
            LEFT JOIN LATERAL (
                SELECT count(*)>0 AS linked,bool_or(a.missing) AS missing,
                    bool_or(NOT a.missing AND p.status IN ('failed','skipped','posting')) AS other_failures
                FROM (
                    SELECT k.balance_account_id, bool_or(COALESCE(v.missing_positions,0)>0) AS missing
                    FROM moysklad_store_balance_links k
                    JOIN moysklad_stores m ON m.company_id=k.company_id AND m.connection_id=k.connection_id AND m.external_id=k.store_external_id
                    LEFT JOIN moysklad_store_valuations v ON v.company_id=k.company_id AND v.snapshot_id=s.id AND v.store_external_id=k.store_external_id
                    WHERE k.company_id=c.company_id AND k.connection_id=c.id AND NOT k.excluded AND k.balance_account_id IS NOT NULL AND NOT m.archived
                    GROUP BY k.balance_account_id
                ) a
                LEFT JOIN moysklad_store_balance_postings p ON p.company_id=c.company_id AND p.connection_id=c.id
                    AND p.snapshot_id=s.id AND p.balance_account_id=a.balance_account_id
            ) links ON true
            WHERE c.company_id=? ORDER BY c.name,c.id
            SQL, [(new \DateTimeImmutable($date, new \DateTimeZone('Europe/Moscow')))->modify('+1 day')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $companyId]);

        return array_map(\App\MoySklad\Application\DTO\StoreSync::from(...), $rows);
    }

    /** @return list<array{name:string,date:string,result:string,attempts:int,created_at:string}> */
    public function history(string $companyId): array
    {
        $rows = $this->db->fetchAllAssociative('SELECT c.name,r.valuation_date AS date,r.status,r.attempts,r.created_at FROM moysklad_store_balance_runs r
            JOIN moysklad_connections c ON c.company_id=r.company_id AND c.id=r.connection_id
            WHERE r.company_id=? ORDER BY r.created_at DESC,r.snapshot_id DESC LIMIT 20', [$companyId]);

        $utc = new \DateTimeZone('UTC');
        $moscow = new \DateTimeZone('Europe/Moscow');

        return array_map(static fn (array $row): array => [
            'created_at' => (new \DateTimeImmutable($row['created_at'], $utc))->setTimezone($moscow)->format('Y-m-d H:i:s.v'),
            'name' => $row['name'], 'date' => $row['date'],
            'result' => \App\MoySklad\Enum\StoreBalanceStatus::from($row['status'])->label(),
            'attempts' => (int) $row['attempts'],
        ], $rows);
    }
}

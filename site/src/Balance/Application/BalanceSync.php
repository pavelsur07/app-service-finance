<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Application\DTO\CashSyncItem;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Balance\Security\BalanceAccess;
use App\Cash\Facade\CashFacade;
use Doctrine\DBAL\Connection;

final readonly class BalanceSync
{
    public function __construct(private Connection $db, private LedgerQuery $ledger, private CashFacade $cash, private BalanceAccess $access)
    {
    }

    /** @return array{enabled:bool,counts:array<string,int>,items:list<CashSyncItem>} */
    public function cash(string $companyId, string $date): array
    {
        $enabled = $this->ledger->cashEnabled($companyId);
        $counts = ['posted' => 0, 'queued' => 0, 'processing' => 0, 'setup' => 0, 'error' => 0];
        $items = [];
        if (!$enabled) {
            return compact('enabled', 'counts', 'items');
        }
        // Итоги и незавершённые задания в одном снимке. Завершённые строки не загружаем в PHP.
        $rows = $this->db->fetchAllAssociativeIndexed(<<<'SQL'
            SELECT s.source_id::text,s.failure,s.due,s.due>clock_timestamp() + interval '2 seconds' AS leased,
                s.due<CURRENT_TIMESTAMP - interval '5 minutes' AS late,o.operation_date,0 AS total
            FROM balance_cash_sources s LEFT JOIN balance_operations o ON o.company_id=s.company_id AND o.id=s.document_id
            WHERE s.company_id=:company AND (s.due IS NOT NULL OR s.failure IS NOT NULL)
            UNION ALL
            SELECT 'posted',NULL,NULL,NULL,NULL,NULL,count(*)
            FROM balance_cash_sources s JOIN balance_operations o ON o.company_id=s.company_id AND o.id=s.document_id
            WHERE s.company_id=:company AND s.due IS NULL AND s.failure IS NULL AND o.operation_date<=:date
            ORDER BY due NULLS FIRST,source_id
            SQL, ['company' => $companyId, 'date' => $date]);
        $counts['posted'] = (int) $rows['posted']['total'];
        unset($rows['posted']);
        $payments = $rows ? $this->cash->balanceSourceSummaries($companyId, array_keys($rows)) : [];
        foreach ($rows as $id => $row) {
            $current = $payments[$id]->date ?? null;
            $prior = $row['operation_date'];
            if (null !== ($current ?? $prior) && min($current ?? $prior, $prior ?? $current) > $date) {
                continue;
            }
            $item = CashSyncItem::from($id, true, $row, $payments[$id] ?? null);
            ++$counts[$item->status];
            $items[] = $item;
        }

        return compact('enabled', 'counts', 'items');
    }

    /** @return list<array{source:string,created_at:string,result:string,document:?string}> */
    public function history(string $companyId): array
    {
        $rows = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT object_id AS source,created_at,changes->>'result' AS result,changes->>'document' AS document
            FROM balance_audit_events WHERE company_id=? AND object_type='cash_sync'
            ORDER BY created_at DESC,id DESC LIMIT 20
            SQL, [$companyId]);

        return array_map(static fn (array $row): array => ['source' => (string) $row['source'], 'created_at' => (string) $row['created_at'], 'result' => (string) $row['result'], 'document' => $row['document']], $rows);
    }

    public function retry(string $companyId, string $actor, ?string $source): int
    {
        return $this->db->transactional(function () use ($companyId, $actor, $source): int {
            $this->access->lockForMutation($companyId, $actor, 'manage');
            if (!$this->db->fetchOne("SELECT id FROM balance_books WHERE company_id=? AND initialized AND cash_settings->>'owner'=? FOR UPDATE", [$companyId, $actor])) {
                return 0;
            }

            return (int) $this->db->executeStatement(<<<'SQL'
                UPDATE balance_cash_sources SET due=CURRENT_TIMESTAMP
                WHERE company_id=:company AND due IS NULL AND failure IS NOT NULL
                  AND (:source::uuid IS NULL OR source_id=:source)
                SQL, ['company' => $companyId, 'source' => $source]);
        });
    }
}

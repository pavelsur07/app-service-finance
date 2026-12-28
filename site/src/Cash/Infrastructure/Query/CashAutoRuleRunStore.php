<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Query;

use App\Cash\Application\DTO\CashAutoRuleRunFilter;
use Doctrine\DBAL\Connection;
use Pagerfanta\Adapter\CallbackAdapter;
use Pagerfanta\Pagerfanta;

/**
 * @phpstan-type FilterData array{from: string, to: string, mode: string, accounts: list<string>, rules: list<string>}
 * @phpstan-type RunRow array{actor_id: string, filters: FilterData, created_at: string, confirmed_at: ?string, dispatch_failed: bool}
 * @phpstan-type ItemInput array{transaction_id: string, occurred_at: string, currency: string, direction: string, amount: string, fingerprint: ?string, details: array<string, mixed>}
 * @phpstan-type ItemRow array{transaction_id: string, occurred_at: string, currency: string, direction: string, amount: string, fingerprint: ?string, status: string, details: array<string, mixed>}
 */
final readonly class CashAutoRuleRunStore
{
    public function __construct(private Connection $db)
    {
    }

    public function create(string $companyId, string $runId, string $actorId, CashAutoRuleRunFilter $filter): void
    {
        $this->db->executeStatement(
            'INSERT INTO cash_auto_rule_run (company_id, id, actor_id, filters, created_at) VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP)',
            [$companyId, $runId, $actorId, json_encode($filter->toArray(), \JSON_THROW_ON_ERROR)],
        );
    }

    /** @param list<ItemInput> $items */
    public function addItems(string $companyId, string $runId, array $items): void
    {
        $this->db->executeStatement(
            <<<'SQL'
                INSERT INTO cash_auto_rule_run_item (company_id, run_id, transaction_id, occurred_at, currency, direction, amount, fingerprint, details, status)
                SELECT :company, :run, i.transaction_id, i.occurred_at, i.currency, i.direction, i.amount, i.fingerprint, i.details,
                       CASE WHEN i.fingerprint IS NULL THEN 'no_change' ELSE 'pending' END
                FROM json_to_recordset(CAST(:items AS json)) AS i(transaction_id uuid, occurred_at date, currency text, direction text, amount numeric, fingerprint text, details json)
                SQL,
            ['company' => $companyId, 'run' => $runId, 'items' => json_encode($items, \JSON_THROW_ON_ERROR)],
        );
    }

    /** @return RunRow|null */
    public function find(string $companyId, string $runId, bool $lock = false): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT actor_id, filters, created_at, confirmed_at, dispatch_failed FROM cash_auto_rule_run WHERE company_id = ? AND id = ?'.($lock ? ' FOR UPDATE' : ''),
            [$companyId, $runId],
        );
        if (false === $row) {
            return null;
        }
        /** @var FilterData $filters */
        $filters = json_decode((string) $row['filters'], true, flags: \JSON_THROW_ON_ERROR);

        return [
            'actor_id' => (string) $row['actor_id'],
            'filters' => $filters,
            'created_at' => (string) $row['created_at'],
            'confirmed_at' => null === $row['confirmed_at'] ? null : (string) $row['confirmed_at'],
            'dispatch_failed' => (bool) $row['dispatch_failed'],
        ];
    }

    public function confirm(string $companyId, string $runId): void
    {
        $this->db->executeStatement(
            "UPDATE cash_auto_rule_run SET confirmed_at = COALESCE(confirmed_at, date_trunc('second', CURRENT_TIMESTAMP)), dispatch_failed = FALSE WHERE company_id = ? AND id = ?",
            [$companyId, $runId],
        );
    }

    public function markDispatchFailed(string $companyId, string $runId): void
    {
        $this->db->executeStatement(
            'UPDATE cash_auto_rule_run SET dispatch_failed = TRUE WHERE company_id = ? AND id = ? AND confirmed_at IS NOT NULL',
            [$companyId, $runId],
        );
    }

    /** @return list<string> */
    public function pendingAfter(string $companyId, string $runId, string $after): array
    {
        /** @var list<string> $ids */
        $ids = $this->db->fetchFirstColumn(
            "SELECT transaction_id FROM cash_auto_rule_run_item WHERE company_id = ? AND run_id = ? AND status = 'pending' AND transaction_id > ? ORDER BY transaction_id LIMIT 100",
            [$companyId, $runId, $after],
        );

        return $ids;
    }

    public function lockPendingFingerprint(string $companyId, string $runId, string $transactionId): ?string
    {
        $value = $this->db->fetchOne(
            "SELECT fingerprint FROM cash_auto_rule_run_item WHERE company_id = ? AND run_id = ? AND transaction_id = ? AND status = 'pending' FOR UPDATE",
            [$companyId, $runId, $transactionId],
        );

        return \is_string($value) ? $value : null;
    }

    public function finishItem(string $companyId, string $runId, string $transactionId, string $status): void
    {
        $this->db->executeStatement(
            "UPDATE cash_auto_rule_run_item SET status = ? WHERE company_id = ? AND run_id = ? AND transaction_id = ? AND status = 'pending'",
            [$status, $companyId, $runId, $transactionId],
        );
    }

    /** @return array<string, int> */
    public function counts(string $companyId, string $runId): array
    {
        return array_map(
            'intval',
            $this->db->fetchAllKeyValue('SELECT status, COUNT(*) FROM cash_auto_rule_run_item WHERE company_id = ? AND run_id = ? GROUP BY status ORDER BY status', [$companyId, $runId]),
        );
    }

    /** @return list<array{currency: string, direction: string, count: int, amount: string}> */
    public function totals(string $companyId, string $runId): array
    {
        /** @var list<array{currency: string, direction: string, count: int, amount: string}> $rows */
        $rows = $this->db->fetchAllAssociative(
            'SELECT currency, direction, COUNT(*) AS count, SUM(amount)::text AS amount FROM cash_auto_rule_run_item WHERE company_id = ? AND run_id = ? AND fingerprint IS NOT NULL GROUP BY currency, direction ORDER BY currency, direction',
            [$companyId, $runId],
        );

        return $rows;
    }

    /** @return list<array{reason: string, currency: string, direction: string, count: int, amount: string}> */
    public function totalsByReason(string $companyId, string $runId): array
    {
        /** @var list<array{reason: string, currency: string, direction: string, count: int, amount: string}> $rows */
        $rows = $this->db->fetchAllAssociative(
            "SELECT reason, currency, direction, COUNT(*) AS count, SUM(amount)::text AS amount
             FROM cash_auto_rule_run_item i CROSS JOIN LATERAL json_array_elements_text(i.details->'reasons') AS r(reason)
             WHERE i.company_id = ? AND i.run_id = ? GROUP BY reason, currency, direction ORDER BY reason, currency, direction",
            [$companyId, $runId],
        );

        return $rows;
    }

    /** @return array<string, int> */
    public function reasons(string $companyId, string $runId): array
    {
        return array_map('intval', $this->db->fetchAllKeyValue(
            "SELECT reason, COUNT(*) FROM cash_auto_rule_run_item i CROSS JOIN LATERAL json_array_elements_text(i.details->'reasons') AS r(reason)
             WHERE i.company_id = ? AND i.run_id = ? GROUP BY reason ORDER BY reason",
            [$companyId, $runId],
        ));
    }

    /** @return list<array{id: string, created_at: string, confirmed_at: string}> */
    public function recent(string $companyId): array
    {
        /** @var list<array{id: string, created_at: string, confirmed_at: string}> $rows */
        $rows = $this->db->fetchAllAssociative(
            'SELECT id, created_at, confirmed_at FROM cash_auto_rule_run WHERE company_id = ? AND confirmed_at IS NOT NULL ORDER BY confirmed_at DESC, id DESC LIMIT 20',
            [$companyId],
        );

        return $rows;
    }

    /** @return Pagerfanta<ItemRow> */
    public function page(string $companyId, string $runId, int $page): Pagerfanta
    {
        $pager = new Pagerfanta(new CallbackAdapter(
            fn (): int => max(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM cash_auto_rule_run_item WHERE company_id = ? AND run_id = ?', [$companyId, $runId])),
            function (int $offset, int $limit) use ($companyId, $runId): array {
                $rows = $this->db->fetchAllAssociative(
                    'SELECT transaction_id, occurred_at, currency, direction, amount, fingerprint, status, details FROM cash_auto_rule_run_item WHERE company_id = ? AND run_id = ?
                     ORDER BY occurred_at DESC, transaction_id DESC LIMIT ? OFFSET ?',
                    [$companyId, $runId, $limit, $offset],
                    [\Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ParameterType::INTEGER],
                );

                return array_map(static function (array $row): array {
                    /** @var ItemRow $item */
                    $item = array_replace($row, ['details' => json_decode((string) $row['details'], true, flags: \JSON_THROW_ON_ERROR)]);

                    return $item;
                }, $rows);
            },
        ));
        $pager->setMaxPerPage(50);
        $pager->setCurrentPage(min(max(1, $page), max(1, $pager->getNbPages())));

        return $pager;
    }
}

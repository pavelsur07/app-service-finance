<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Query;

use Doctrine\DBAL\Connection;

/**
 * Планы и результаты пакетного назначения статьи. Транзакцией владеет вызывающий Action.
 *
 * @phpstan-type Previous array{category: string|null, source: string|null, links: list<string>}
 * @phpstan-type Batch array{id: string, category_id: string, category_name: string, category_flow: string, confirm_key: string|null, confirmed_no: int|null, confirmed_at: string|null, undone_at: string|null, rule_id: string|null}
 * @phpstan-type ItemInput array{transaction_id: string, currency: string, direction: string, amount: string, fingerprint: string}
 * @phpstan-type Item array{fingerprint: string, previous: Previous|null, after_fingerprint: string|null}
 * @phpstan-type Total array{currency: string, direction: string, count: int, amount: string}
 */
final readonly class CashAssignmentBatchStore
{
    public function __construct(private Connection $db)
    {
    }

    /** @param list<ItemInput> $items */
    public function create(string $companyId, string $id, string $actorId, string $categoryId, string $categoryName, string $categoryFlow, array $items): void
    {
        // Неподтверждённые планы — черновики: старше суток они уже не нужны.
        $this->db->executeStatement(
            "DELETE FROM cash_assignment_batch WHERE company_id = ? AND actor_id = ? AND confirmed_at IS NULL AND created_at < CURRENT_TIMESTAMP - INTERVAL '1 day'",
            [$companyId, $actorId],
        );
        $this->db->executeStatement(
            'INSERT INTO cash_assignment_batch (company_id, id, actor_id, category_id, category_name, category_flow, created_at) VALUES (?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)',
            [$companyId, $id, $actorId, $categoryId, $categoryName, $categoryFlow],
        );
        $this->db->executeStatement(
            <<<'SQL'
                INSERT INTO cash_assignment_batch_item (company_id, batch_id, transaction_id, currency, direction, amount, fingerprint)
                SELECT :company, :batch, i.transaction_id, i.currency, i.direction, i.amount, i.fingerprint
                FROM json_to_recordset(CAST(:items AS json)) AS i(transaction_id uuid, currency text, direction text, amount numeric, fingerprint text)
                SQL,
            ['company' => $companyId, 'batch' => $id, 'items' => json_encode($items, \JSON_THROW_ON_ERROR)],
        );
    }

    /** @return Batch|null */
    public function lock(string $companyId, string $actorId, string $id): ?array
    {
        return $this->batch('id = ? FOR UPDATE', [$companyId, $actorId, $id]);
    }

    /** @return Batch|null */
    public function find(string $companyId, string $actorId, string $id): ?array
    {
        return $this->batch('id = ?', [$companyId, $actorId, $id]);
    }

    /**
     * Последнее подтверждённое назначение пользователя, в том числе уже отменённое.
     *
     * @return Batch|null
     */
    public function last(string $companyId, string $actorId): ?array
    {
        return $this->batch('confirmed_no IS NOT NULL ORDER BY confirmed_no DESC LIMIT 1', [$companyId, $actorId]);
    }

    public function isKeyUsedByAnother(string $companyId, string $id, string $key): bool
    {
        return false !== $this->db->fetchOne('SELECT 1 FROM cash_assignment_batch WHERE company_id = ? AND confirm_key = ? AND id <> ?', [$companyId, $key, $id]);
    }

    /** @return array<string, Item> по ID операции, в порядке ID */
    public function items(string $companyId, string $id, bool $appliedOnly = false): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT transaction_id, fingerprint, previous, after_fingerprint FROM cash_assignment_batch_item WHERE company_id = ? AND batch_id = ?'
            .($appliedOnly ? ' AND after_fingerprint IS NOT NULL' : '').' ORDER BY transaction_id',
            [$companyId, $id],
        );
        $items = [];
        foreach ($rows as $row) {
            /** @var Previous|null $previous */
            $previous = null === $row['previous'] ? null : json_decode((string) $row['previous'], true, flags: \JSON_THROW_ON_ERROR);
            $items[(string) $row['transaction_id']] = [
                'fingerprint' => (string) $row['fingerprint'],
                'previous' => $previous,
                'after_fingerprint' => null === $row['after_fingerprint'] ? null : (string) $row['after_fingerprint'],
            ];
        }

        return $items;
    }

    /** @param list<array{transaction_id: string, previous: Previous, after_fingerprint: string}> $applied */
    public function confirm(string $companyId, string $id, string $key, array $applied): void
    {
        // Номер, а не время: два назначения одной секунды тоже имеют порядок. Гонку исключает блокировка компании.
        $this->db->executeStatement(
            'UPDATE cash_assignment_batch SET confirm_key = :key, confirmed_at = CURRENT_TIMESTAMP,
                confirmed_no = (SELECT COALESCE(MAX(confirmed_no), 0) + 1 FROM cash_assignment_batch WHERE company_id = :company)
             WHERE company_id = :company AND id = :id AND confirmed_at IS NULL',
            ['key' => $key, 'company' => $companyId, 'id' => $id],
        );
        $this->db->executeStatement(
            <<<'SQL'
                UPDATE cash_assignment_batch_item t SET previous = i.previous, after_fingerprint = i.after_fingerprint
                FROM json_to_recordset(CAST(:items AS json)) AS i(transaction_id uuid, previous json, after_fingerprint text)
                WHERE t.company_id = :company AND t.batch_id = :id AND t.transaction_id = i.transaction_id
                SQL,
            ['company' => $companyId, 'id' => $id, 'items' => json_encode($applied, \JSON_THROW_ON_ERROR)],
        );
    }

    public function undo(string $companyId, string $id): void
    {
        // Не CURRENT_TIMESTAMP: начало транзакции раньше ожидания блокировки, и задание, поставленное в это время, казалось бы новым. Усечение: столбец округляет секунду вверх.
        $this->db->executeStatement("UPDATE cash_assignment_batch SET undone_at = date_trunc('second', clock_timestamp()) WHERE company_id = ? AND id = ? AND undone_at IS NULL", [$companyId, $id]);
    }

    /**
     * Человек снял статью с операции отменой пакета: задание автоматики, поставленное до этого, устарело.
     *
     * @param string|null $queuedAt когда поставлено задание (время БД или ISO 8601 с зоной); null — отмена в любое время
     */
    public function isUndoneSince(string $companyId, string $transactionId, ?string $queuedAt): bool
    {
        return false !== $this->db->fetchOne(
            // undone_at хранится с точностью до секунды: внутри одной секунды прав человек.
            "SELECT 1 FROM cash_assignment_batch_item i JOIN cash_assignment_batch b ON b.company_id = i.company_id AND b.id = i.batch_id
             WHERE i.company_id = :company AND i.transaction_id = :transaction AND i.after_fingerprint IS NOT NULL AND b.undone_at IS NOT NULL
               AND (CAST(:queued AS TIMESTAMPTZ) IS NULL OR b.undone_at >= date_trunc('second', CAST(:queued AS TIMESTAMPTZ)))
             LIMIT 1",
            ['company' => $companyId, 'transaction' => $transactionId, 'queued' => $queuedAt],
        );
    }

    /** @return list<string> статьи последних назначений пользователя, свежие сверху */
    public function recentCategoryIds(string $companyId, string $actorId): array
    {
        return array_map('strval', $this->db->fetchFirstColumn(
            'SELECT category_id FROM cash_assignment_batch WHERE company_id = ? AND actor_id = ? AND confirmed_no IS NOT NULL AND undone_at IS NULL GROUP BY category_id ORDER BY MAX(confirmed_no) DESC LIMIT 5',
            [$companyId, $actorId],
        ));
    }

    /** @return list<Total> */
    public function appliedTotals(string $companyId, string $id): array
    {
        /** @var list<Total> $rows */
        $rows = $this->db->fetchAllAssociative(
            'SELECT currency, direction, COUNT(*) AS count, SUM(amount)::text AS amount FROM cash_assignment_batch_item
             WHERE company_id = ? AND batch_id = ? AND after_fingerprint IS NOT NULL GROUP BY currency, direction ORDER BY currency, direction',
            [$companyId, $id],
        );

        return $rows;
    }

    /**
     * @param list<string> $params
     *
     * @return Batch|null
     */
    private function batch(string $where, array $params): ?array
    {
        /** @var Batch|false $row */
        $row = $this->db->fetchAssociative(
            // Правило из назначения носит его ID: CashAssignmentRuleDraft.
            'SELECT id, category_id, category_name, category_flow, confirm_key, confirmed_no, confirmed_at, undone_at,
                (SELECT r.id FROM cash_transaction_auto_rule r WHERE r.company_id = b.company_id AND r.id = b.id) AS rule_id
             FROM cash_assignment_batch b WHERE company_id = ? AND actor_id = ? AND '.$where,
            $params,
        );

        return false === $row ? null : $row;
    }
}

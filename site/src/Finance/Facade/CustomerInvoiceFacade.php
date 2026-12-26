<?php

declare(strict_types=1);

namespace App\Finance\Facade;

use Doctrine\DBAL\Connection;

/** Реестр внешних счетов. Операций ОПиУ или ДДС не создаёт. */
final readonly class CustomerInvoiceFacade
{
    public const PAGE_SIZE = 25;

    public function __construct(private Connection $db)
    {
    }

    /**
     * @param list<string> $organizations
     * @param iterable<list<\stdClass|null>> $parts null означает ошибку документа
     *
     * @return array{applied:int, cancelled:int, errors:int, issues:list<array{part:int,document:int,code:string}>}
     */
    public function applySnapshot(
        string $companyId,
        string $source,
        string $connectionId,
        array $organizations,
        string $from,
        string $to,
        string $snapshot,
        iterable $parts,
        bool $complete,
    ): array {
        if (!$this->db->isTransactionActive()) {
            throw new \LogicException('Реестр обновляется в транзакции импорта.');
        }
        $this->db->executeQuery('SELECT pg_advisory_xact_lock(hashtext(?), hashtext(?))', ['customer_invoice', $companyId.':'.$source.':'.$connectionId]);
        $scope = ['company' => $companyId, 'source' => $source, 'connection' => $connectionId, 'at' => $snapshot];
        $applied = $errors = $cancelled = 0;
        // До пяти миллионов документов. Индекс повтора живёт в БД до конца транзакции.
        $this->db->executeStatement('CREATE TEMP TABLE IF NOT EXISTS customer_invoice_seen (organization uuid, invoice uuid, PRIMARY KEY (organization, invoice)) ON COMMIT DROP');
        $this->db->executeStatement('TRUNCATE pg_temp.customer_invoice_seen');
        $issues = [];
        $part = 0;
        foreach ($parts as $documents) {
            ++$part;
            $positions = [];
            $valid = [];
            foreach ($documents as $index => $doc) {
                if (null === $doc || !\in_array($doc->organization_guid, $organizations, true) || $doc->date < $from || $doc->date > $to) {
                    ++$errors;
                    if (\count($issues) < 100) {
                        $issues[] = ['part' => $part, 'document' => $index + 1, 'code' => 'invalid_invoice'];
                    }
                    continue;
                }
                $key = $doc->organization_guid.':'.$doc->guid;
                if (isset($valid[$key])) {
                    ++$errors;
                    if (\count($issues) < 100) {
                        $issues[] = ['part' => $part, 'document' => $index + 1, 'code' => 'duplicate_invoice'];
                    }
                    continue;
                }
                $positions[$key] = $index + 1;
                $valid[$key] = $doc;
            }
            if ([] === $valid) {
                continue;
            }
            $json = json_encode(array_values($valid), \JSON_THROW_ON_ERROR);
            $unique = $this->db->fetchFirstColumn(<<<'SQL'
                INSERT INTO pg_temp.customer_invoice_seen
                SELECT (d->>'organization_guid')::uuid, (d->>'guid')::uuid
                FROM jsonb_array_elements(CAST(? AS jsonb)) d ON CONFLICT DO NOTHING
                RETURNING organization::text || ':' || invoice::text
                SQL, [$json]);
            foreach (array_diff_key($positions, array_flip($unique)) as $position) {
                ++$errors;
                if (\count($issues) < 100) {
                    $issues[] = ['part' => $part, 'document' => $position, 'code' => 'duplicate_invoice'];
                }
            }
            // Пустой новый снимок защищает от поздней вставки ранее неизвестного счёта.
            $applied += (int) $this->db->executeStatement(<<<'SQL'
                INSERT INTO customer_invoice AS i
                    (company_id, source, connection_id, organization_id, external_id, invoice_date, snapshot_at, cancelled, payload)
                SELECT :company, :source, :connection, (d->>'organization_guid')::uuid, (d->>'guid')::uuid,
                    (d->>'date')::date, :at, COALESCE(d->>'status' = 'cancelled', false) OR (d->>'deletion_mark')::boolean, d
                FROM jsonb_array_elements(CAST(:documents AS jsonb)) d
                WHERE NOT EXISTS (
                    SELECT 1 FROM customer_invoice_snapshot s
                    WHERE s.company_id = :company AND s.source = :source AND s.connection_id = :connection
                      AND s.organization_id = (d->>'organization_guid')::uuid
                      AND (d->>'date')::date BETWEEN s.period_from AND s.period_to AND s.snapshot_at >= :at
                )
                ON CONFLICT (company_id, source, connection_id, organization_id, external_id) DO UPDATE SET
                    invoice_date = EXCLUDED.invoice_date, snapshot_at = EXCLUDED.snapshot_at,
                    cancelled = EXCLUDED.cancelled, payload = EXCLUDED.payload
                WHERE i.snapshot_at < EXCLUDED.snapshot_at
                SQL, $scope + ['documents' => $json]);
        }
        if ($complete && 0 === $errors) {
            $params = $scope + ['start' => $from, 'end' => $to, 'orgs' => json_encode($organizations, \JSON_THROW_ON_ERROR)];
            $cancelled = (int) $this->db->executeStatement(<<<'SQL'
                UPDATE customer_invoice SET cancelled = true, snapshot_at = :at
                WHERE company_id = :company AND source = :source AND connection_id = :connection
                  AND organization_id IN (SELECT jsonb_array_elements_text(CAST(:orgs AS jsonb))::uuid)
                  AND invoice_date BETWEEN :start AND :end AND snapshot_at < :at AND NOT cancelled
                SQL, $params);
            $this->db->executeStatement(<<<'SQL'
                INSERT INTO customer_invoice_snapshot AS s
                    (company_id, source, connection_id, organization_id, period_from, period_to, snapshot_at)
                SELECT :company, :source, :connection, jsonb_array_elements_text(CAST(:orgs AS jsonb))::uuid, :start, :end, :at
                ON CONFLICT (company_id, source, connection_id, organization_id, period_from, period_to)
                DO UPDATE SET snapshot_at = EXCLUDED.snapshot_at WHERE s.snapshot_at < EXCLUDED.snapshot_at
                SQL, $params);
        }

        return compact('applied', 'cancelled', 'errors', 'issues');
    }

    /**
     * @return array{rows:list<array<string,mixed>>,totals:list<array<string,mixed>>,total:int} total — счетов по фильтру на всех страницах
     */
    public function page(string $companyId, string $source, string $connectionId, string $today, string $status, bool $showCancelled, int $page): array
    {
        $scope = 'company_id = :company AND source = :source AND connection_id = :connection';
        $params = ['company' => $companyId, 'source' => $source, 'connection' => $connectionId];
        if ('' !== $status) {
            $scope .= " AND payload->>'status' = :status";
            $params['status'] = $status;
        }
        $totals = $this->db->fetchAllAssociative(<<<SQL
            WITH amounts AS (
                SELECT payload->>'currency' AS currency, (payload->>'amount')::numeric AS amount,
                    (payload->>'paid_amount')::numeric AS paid, (payload->>'due_date')::date AS due
                FROM customer_invoice WHERE $scope AND NOT cancelled
                    AND (payload->>'posted')::boolean AND NOT (payload->>'deletion_mark')::boolean
                    AND NULLIF(payload->>'currency', '') IS NOT NULL
            )
            SELECT currency, SUM(amount) AS issued, SUM(paid) AS paid,
                SUM(GREATEST(0, amount - paid)) FILTER (WHERE paid IS NOT NULL) AS outstanding,
                SUM(CASE WHEN due < :today THEN GREATEST(0, amount - paid) ELSE 0 END) FILTER (WHERE paid IS NOT NULL) AS overdue,
                COUNT(*) FILTER (WHERE paid IS NULL) AS unknown
            FROM amounts GROUP BY currency ORDER BY currency
            SQL, $params + ['today' => $today]);
        if (!$showCancelled) {
            $scope .= ' AND NOT cancelled';
        }
        $total = (int) $this->db->fetchOne('SELECT COUNT(*) FROM customer_invoice WHERE '.$scope, $params);
        $rows = $this->db->fetchAllAssociative(
            "SELECT external_id, organization_id, invoice_date, cancelled, payload - 'items' AS data
             FROM customer_invoice WHERE ".$scope.' ORDER BY invoice_date DESC, organization_id, external_id LIMIT '.self::PAGE_SIZE.' OFFSET '.(self::PAGE_SIZE * max(0, $page - 1)),
            $params,
        );
        foreach ($rows as $i => $row) {
            $rows[$i]['data'] = json_decode($row['data'], true, flags: \JSON_THROW_ON_ERROR);
        }

        return compact('rows', 'totals', 'total');
    }

    /** @return array{cancelled:bool,data:array<string,mixed>}|null */
    public function detail(string $companyId, string $source, string $connectionId, string $organization, string $id): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT payload, cancelled FROM customer_invoice WHERE company_id = ? AND source = ? AND connection_id = ? AND organization_id = ? AND external_id = ?',
            [$companyId, $source, $connectionId, $organization, $id],
        );

        return false === $row ? null : ['cancelled' => $row['cancelled'], 'data' => json_decode($row['payload'], true, flags: \JSON_THROW_ON_ERROR)];
    }
}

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
     * @return array{applied:int, cancelled:int, errors:int, conflicts:int, stale:int, duplicates:int, scopes:array<string,array<string,int|bool>>, issues:list<array{part:int,document:int,code:string}>}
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
        $zero = ['applied' => 0, 'errors' => 0, 'cancelled' => 0, 'conflicts' => 0, 'stale' => 0, 'duplicates' => 0];
        $scopes = array_fill_keys($organizations, $zero);
        $counts = $zero;
        $issues = [];
        $unknown = false;
        // Проверяем все части до записи. Противоречивый дубль не выбирает победителя по порядку доставки.
        $this->db->executeStatement(<<<'SQL'
            CREATE TEMP TABLE IF NOT EXISTS customer_invoice_seen (
                organization uuid, invoice uuid, part int, pos int, payload jsonb, outcome text, repeated boolean DEFAULT false,
                PRIMARY KEY (organization, invoice)
            ) ON COMMIT DROP
            SQL);
        $this->db->executeStatement('TRUNCATE pg_temp.customer_invoice_seen');
        $part = 0;
        foreach ($parts as $documents) {
            ++$part;
            $values = [];
            foreach ($documents as $index => $doc) {
                if (null === $doc || !isset($scopes[$doc->organization_guid]) || $doc->date < $from || $doc->date > $to) {
                    $unknown = true;
                    ++$counts['errors'];
                    if (\count($issues) < 100) {
                        $issues[] = ['part' => $part, 'document' => $index + 1, 'code' => 'invalid_invoice'];
                    }
                    continue;
                }
                $values[] = ['pos' => $index + 1, 'payload' => $doc];
            }
            if (!$values) {
                continue;
            }
            $duplicates = $this->db->fetchAllAssociative(<<<'SQL'
                WITH batch AS (
                    SELECT (payload->>'organization_guid')::uuid AS org, (payload->>'guid')::uuid AS guid, pos, payload
                    FROM jsonb_to_recordset(?::jsonb) d(pos int, payload jsonb)
                ), numbered AS (
                    SELECT org, guid, pos, payload, row_number() OVER (PARTITION BY org, guid ORDER BY pos) AS n,
                        count(*) OVER (PARTITION BY org, guid) AS total FROM batch
                ), saved AS (
                    INSERT INTO pg_temp.customer_invoice_seen (organization, invoice, part, pos, payload, repeated)
                    SELECT org, guid, ?, pos, payload, total > 1 FROM numbered WHERE n = 1
                    ON CONFLICT (organization, invoice) DO UPDATE SET repeated = true
                    RETURNING organization, invoice, part
                )
                SELECT org, numbered.pos FROM numbered JOIN saved ON organization = org AND invoice = guid
                WHERE n > 1 OR saved.part <> ?
                SQL, [json_encode($values, \JSON_THROW_ON_ERROR), $part, $part]);
            foreach ($duplicates as $duplicate) {
                ++$scopes[$duplicate['org']]['errors'];
                if (\count($issues) < 100) {
                    $issues[] = ['part' => $part, 'document' => $duplicate['pos'], 'code' => 'duplicate_invoice'];
                }
            }
        }
        $this->db->executeStatement(<<<'SQL'
            UPDATE pg_temp.customer_invoice_seen d SET outcome = CASE
                WHEN i.snapshot_at > :at THEN 'stale'
                WHEN i.payload = d.payload AND i.cancelled = (COALESCE(d.payload->>'status' = 'cancelled', false)
                    OR (d.payload->>'deletion_mark')::boolean) THEN 'duplicates'
                ELSE 'conflicts' END
            FROM customer_invoice i WHERE i.company_id = :company AND i.source = :source AND i.connection_id = :connection
                AND i.organization_id = d.organization AND i.external_id = d.invoice AND i.snapshot_at >= :at AND NOT d.repeated
            SQL, $scope);
        $this->db->executeStatement(<<<'SQL'
            UPDATE pg_temp.customer_invoice_seen d SET outcome = (
                SELECT CASE WHEN max(s.snapshot_at) > :at THEN 'stale' WHEN max(s.snapshot_at) = :at THEN 'conflicts' END
                FROM customer_invoice_snapshot s WHERE s.company_id = :company AND s.source = :source AND s.connection_id = :connection
                    AND s.organization_id = d.organization AND (d.payload->>'date')::date BETWEEN s.period_from AND s.period_to
            ) WHERE NOT d.repeated AND d.outcome IS NULL
            SQL, $scope);
        foreach ($this->db->fetchAllAssociative('SELECT organization, outcome, count(*) AS n FROM pg_temp.customer_invoice_seen WHERE outcome IS NOT NULL GROUP BY organization, outcome') as $row) {
            $scopes[$row['organization']][$row['outcome']] = (int) $row['n'];
            if ('conflicts' === $row['outcome']) {
                $scopes[$row['organization']]['errors'] += (int) $row['n'];
            }
        }
        foreach ($this->db->fetchAllAssociative("SELECT part, pos FROM pg_temp.customer_invoice_seen WHERE outcome = 'conflicts' ORDER BY part, pos LIMIT 100") as $row) {
            if (\count($issues) < 100) {
                $issues[] = ['part' => $row['part'], 'document' => $row['pos'], 'code' => 'snapshot_collision'];
            }
        }
        $written = $this->db->fetchAllKeyValue(<<<'SQL'
            WITH applied AS (
                INSERT INTO customer_invoice AS i
                    (company_id, source, connection_id, organization_id, external_id, invoice_date, snapshot_at, cancelled, payload)
                SELECT :company, :source, :connection, organization, invoice, (payload->>'date')::date, :at,
                    COALESCE(payload->>'status' = 'cancelled', false) OR (payload->>'deletion_mark')::boolean, payload
                FROM pg_temp.customer_invoice_seen WHERE NOT repeated AND outcome IS NULL
                ON CONFLICT (company_id, source, connection_id, organization_id, external_id) DO UPDATE SET
                    invoice_date = EXCLUDED.invoice_date, snapshot_at = EXCLUDED.snapshot_at,
                    cancelled = EXCLUDED.cancelled, payload = EXCLUDED.payload
                WHERE i.snapshot_at < EXCLUDED.snapshot_at RETURNING organization_id
            ) SELECT organization_id, count(*) FROM applied GROUP BY organization_id
            SQL, $scope);
        $eligible = [];
        foreach ($scopes as $org => $stats) {
            $scopes[$org]['applied'] = (int) ($written[$org] ?? 0);
            if ($complete && !$unknown && !$stats['errors']) {
                $eligible[] = $org;
            }
        }
        if ($eligible) {
            $params = $scope + ['start' => $from, 'end' => $to, 'orgs' => json_encode($eligible, \JSON_THROW_ON_ERROR)];
            // Advance tombstones too, without counting a second cancellation.
            $this->db->executeStatement(<<<'SQL'
                UPDATE customer_invoice SET snapshot_at = :at
                WHERE company_id = :company AND source = :source AND connection_id = :connection
                  AND organization_id IN (SELECT jsonb_array_elements_text(CAST(:orgs AS jsonb))::uuid)
                  AND invoice_date BETWEEN :start AND :end AND snapshot_at < :at AND cancelled
                SQL, $params);
            $cancelled = $this->db->fetchAllKeyValue(<<<'SQL'
                WITH removed AS (
                    UPDATE customer_invoice SET cancelled = true, snapshot_at = :at
                    WHERE company_id = :company AND source = :source AND connection_id = :connection
                      AND organization_id IN (SELECT jsonb_array_elements_text(CAST(:orgs AS jsonb))::uuid)
                      AND invoice_date BETWEEN :start AND :end AND snapshot_at < :at AND NOT cancelled
                    RETURNING organization_id
                ) SELECT organization_id, count(*) FROM removed GROUP BY organization_id
                SQL, $params);
            $this->db->executeStatement(<<<'SQL'
                INSERT INTO customer_invoice_snapshot AS s
                    (company_id, source, connection_id, organization_id, period_from, period_to, snapshot_at)
                SELECT :company, :source, :connection, jsonb_array_elements_text(CAST(:orgs AS jsonb))::uuid, :start, :end, :at
                ON CONFLICT (company_id, source, connection_id, organization_id, period_from, period_to)
                DO UPDATE SET snapshot_at = EXCLUDED.snapshot_at WHERE s.snapshot_at < EXCLUDED.snapshot_at
                SQL, $params);
        }
        foreach ($scopes as $org => $stats) {
            $scopes[$org]['cancelled'] = (int) ($cancelled[$org] ?? 0);
            foreach ($zero as $key => $unused) {
                $counts[$key] += $scopes[$org][$key];
            }
            $scopes[$org]['success'] = $complete && !$unknown && !$stats['errors'] && (!$stats['stale'] || $stats['applied'] > 0);
        }

        return $counts + compact('issues', 'scopes');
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

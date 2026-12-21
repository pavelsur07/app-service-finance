<?php

declare(strict_types=1);

namespace App\Finance\Facade;

use Doctrine\DBAL\Connection;

/** Реестр внешних счетов. Операций ОПиУ или ДДС не создаёт. */
final readonly class CustomerInvoiceFacade
{
    public function __construct(private Connection $db)
    {
    }

    /**
     * @param list<string> $organizations
     * @param iterable<list<\stdClass|null>> $parts null означает ошибку документа
     *
     * @return array{applied:int, cancelled:int, errors:int}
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
        foreach ($parts as $documents) {
            $valid = [];
            foreach ($documents as $doc) {
                if (null === $doc || !\in_array($doc->organization_guid, $organizations, true) || $doc->date < $from || $doc->date > $to) {
                    ++$errors;
                    continue;
                }
                $key = $doc->organization_guid.':'.$doc->guid;
                if (isset($valid[$key])) {
                    ++$errors;
                    continue;
                }
                $valid[$key] = $doc;
            }
            if ([] === $valid) {
                continue;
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
                SQL, $scope + ['documents' => json_encode(array_values($valid), \JSON_THROW_ON_ERROR)]);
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

        return compact('applied', 'cancelled', 'errors');
    }
}

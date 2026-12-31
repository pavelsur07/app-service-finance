<?php

declare(strict_types=1);

namespace App\OneC\MessageHandler;

use App\OneC\Application\ImportInvoicesAction;
use App\OneC\Application\ImportStatementsAction;
use App\OneC\Application\StatementV2;
use App\OneC\Message\ImportPackage;
use App\Shared\Service\Storage\ObjectStorageInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ImportPackageHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private ObjectStorageInterface $storage,
        private ImportStatementsAction $statements,
        private ImportInvoicesAction $invoices,
        private \App\Company\Facade\CompanyFacade $companies,
        private \Symfony\Contracts\EventDispatcher\EventDispatcherInterface $events,
    ) {
    }

    public function __invoke(ImportPackage $message): void
    {
        $result = $this->process($message, false);
        if (!empty($result['updated']) || !empty($result['deactivated']) || !empty($result['restored'])) {
            $this->events->dispatch(new \App\Cash\Domain\Event\CashTransactionsChanged($message->companyId));
        }
        if (isset($result['applied_at']) || [] === $result) {
            $this->em->getConnection()->executeStatement(
                <<<'SQL'
                    WITH available AS (
                        SELECT id FROM onec_connection WHERE id = ? AND company_id = ? FOR NO KEY UPDATE SKIP LOCKED
                    )
                    UPDATE onec_connection c SET last_applied_at = (p.import_result->>'applied_at')::timestamp
                    FROM onec_package p JOIN available a ON a.id = p.connection_id WHERE c.id = a.id
                        AND p.package_id = ? AND p.part = 1 AND p.import_result->>'applied_at' IS NOT NULL
                        AND (c.last_applied_at IS NULL OR c.last_applied_at < (p.import_result->>'applied_at')::timestamp)
                    SQL, [$message->connectionId, $message->companyId, $message->packageId],
            );
        }
    }

    /** @return array<string,mixed> */
    public function preview(ImportPackage $message): array
    {
        return $this->process($message, true);
    }

    /** @return array<string,mixed> */
    private function process(ImportPackage $message, bool $preview): array
    {
        $started = hrtime(true);
        $db = $this->em->getConnection();
        $ids = [$message->connectionId, $message->packageId, $message->companyId];
        $parts = $db->fetchAllAssociative(<<<'SQL'
            SELECT p.reconcile, p.part, p.parts_total, p.storage_path, p.sha256, p.document_count, jsonb_array_length(p.warnings) AS warnings
            FROM onec_package p JOIN onec_connection c ON c.id = p.connection_id
            WHERE p.connection_id = ? AND p.package_id = ? AND c.company_id = ? AND c.status = 'connected'
            ORDER BY p.part
            SQL, $ids);
        if ([] === $parts || \count($parts) !== (int) $parts[0]['parts_total']) {
            return [];
        }

        // Читаем хранилище до блокировки. В памяти одновременно только одна часть.
        $file = new \SplTempFileObject();
        $lengths = [];
        foreach ($parts as $index => $part) {
            if ($index + 1 !== $part['part'] || $part['parts_total'] !== \count($parts)) {
                return [];
            }
            $bytes = gzdecode($this->storage->read($part['storage_path']), 10485760);
            if (false === $bytes || hash('sha256', $bytes) !== $part['sha256'] || $file->fwrite($bytes) !== \strlen($bytes)) {
                throw new \RuntimeException('Не удалось проверить и подготовить часть пакета 1С.');
            }
            $lengths[] = \strlen($bytes);
        }
        $file->rewind();

        return $this->em->wrapInTransaction(function () use ($db, $file, $lengths, $ids, $message, $parts, $started, $preview): array {
            if ($parts[0]['reconcile'] && !$preview) {
                $this->companies->lockFinancialMaintenance($message->companyId);
            }
            $db->executeQuery('SELECT pg_advisory_xact_lock(hashtext(?), hashtext(?))', ['onec_import', $message->connectionId]);
            $header = $db->fetchAssociative(<<<'SQL'
                SELECT p.*, c.base_id, c.reconcile_enabled FROM onec_package p JOIN onec_connection c ON c.id = p.connection_id
                WHERE p.connection_id = ? AND p.package_id = ? AND c.company_id = ? AND c.status = 'connected'
                  AND p.part = 1 AND (CAST(? AS boolean) OR p.import_result IS NULL OR p.import_result->>'code' = 'processing_failed' OR (NOT p.reconcile AND CAST(? AS boolean)))
                FOR KEY SHARE OF c FOR UPDATE OF p
                SQL, [...$ids, $preview ? 'true' : 'false', $message->reprocess ? 'true' : 'false']);
            if (false === $header) {
                return [];
            }
            $warnings = array_filter($parts, static fn (array $part): bool => 0 !== $part['warnings']);
            if ($warnings) {
                $header['snapshot_complete'] = false;
                $header['include_open_outside_period'] = true;
            }
            $allowed = $db->fetchFirstColumn('SELECT guid FROM onec_organization WHERE connection_id = ? AND export_allowed AND present FOR SHARE', [$message->connectionId]);
            $organizations = json_decode($header['organization_guids'] ?? '[]', true, flags: \JSON_THROW_ON_ERROR);
            if ($preview && 'bank_statements' !== $header['kind']) {
                return [];
            }
            if (!$preview && $header['reconcile'] && !$header['reconcile_enabled']) {
                $result = ['code' => 'unsupported_sync_mode', 'error' => 'Исправления выписок отключены.'];
            } elseif ([] === $organizations || [] !== array_diff($organizations, $allowed)) {
                $result = ['code' => 'organization_unavailable', 'error' => 'Загрузка организации недоступна'];
            } elseif ('invoices' === $header['kind']) {
                $result = ($this->invoices)($message, $header, $this->documents($file, $lengths, $header['kind']));
                // Маркер старого coverage добавлен после реальных документов части.
                foreach ($result['issues'] as $index => $issue) {
                    if ($issue['document'] > $parts[$issue['part'] - 1]['document_count']) {
                        $result['issues'][$index]['document'] = null;
                        $result['issues'][$index]['code'] = 'partial_snapshot';
                    }
                }
            } else {
                $result = ($this->statements)($message, $header, $this->documents($file, $lengths, $header['kind'], $preview), $preview);
            }
            if ($preview) {
                return $result;
            }
            $documents = array_sum(array_column($parts, 'document_count'));
            $result['processing_ms'] = (int) ((hrtime(true) - $started) / 1000000);
            $result['queue_seconds'] = max(0, time() - strtotime($header['queued_at'] ?? 'now'));
            if (isset($result['scopes'])) {
                $coverage = 'invoices' === $header['kind']
                    ? "SELECT organization_id AS org, period_from, period_to FROM customer_invoice_snapshot WHERE company_id = ? AND source = 'onec' AND connection_id = ? AND snapshot_at > ?"
                    : 'SELECT organization_guid AS org, period_from, period_to FROM onec_coverage WHERE connection_id = ? AND snapshot_at > ?';
                $params = [$message->connectionId, $header['snapshot_at']];
                if ('invoices' === $header['kind']) {
                    array_unshift($params, $message->companyId);
                }
                $covered = $db->fetchFirstColumn("SELECT org FROM ($coverage) c GROUP BY org HAVING range_agg(daterange(period_from, period_to, '[]')) @> daterange(?, ?, '[]')",
                    [...$params, $header['period_from'], $header['period_to']]);
                foreach (array_intersect($organizations, $covered) as $org) {
                    $result['scopes'][$org]['success'] = false;
                }
            }
            $result['applied_at'] = null;
            if (!isset($result['error']) && !$warnings && empty($result['errors']) && empty($result['unlinked']) && empty($result['missing'])
                && (!$header['reconcile'] || $header['snapshot_complete'])
                && ('invoices' !== $header['kind'] || !$header['include_open_outside_period'])
                && (0 === $documents || ($result['stale'] ?? 0) < $documents)
                && (!isset($result['scopes']) || \in_array(true, array_column($result['scopes'], 'success'), true))
                && !$message->reprocess) {
                $result['applied_at'] = $db->fetchOne('SELECT clock_timestamp()::timestamp(0)');
            }
            if (!$message->reprocess) {
                $states = [];
                foreach ($organizations as $org) {
                    $stats = $result['scopes'][$org] ?? array_intersect_key($result, array_flip(['created', 'duplicates', 'errors', 'skipped', 'unlinked', 'code']));
                    $stats['success'] = !$warnings && ($stats['success'] ?? isset($result['applied_at']));
                    $states[] = ['org' => $org, 'stats' => $stats];
                }
                $db->executeStatement(<<<'SQL'
                    INSERT INTO onec_exchange AS e (connection_id, organization_guid, kind, package_id, result, success_at)
                    SELECT ?, org, ?, ?, stats, CASE WHEN (stats->>'success')::boolean THEN clock_timestamp() END
                    FROM jsonb_to_recordset(?::jsonb) d(org uuid, stats jsonb) ORDER BY org
                    ON CONFLICT (connection_id, organization_guid, kind) DO UPDATE SET
                        package_id = excluded.package_id, result = excluded.result,
                        success_at = COALESCE(excluded.success_at, e.success_at),
                        notified_at = CASE WHEN excluded.success_at IS NULL THEN e.notified_at END
                    SQL, [$message->connectionId, $header['kind'], $message->packageId, json_encode($states, \JSON_THROW_ON_ERROR)]);
            }
            $db->executeStatement('UPDATE onec_package SET import_result = CAST(? AS jsonb) WHERE connection_id = ? AND package_id = ? AND part = 1',
                [json_encode($result, \JSON_THROW_ON_ERROR), $message->connectionId, $message->packageId]);

            return $result;
        });
    }

    /**
     * @param list<int> $lengths
     *
     * @return \Generator<int, list<mixed>>
     */
    private function documents(\SplTempFileObject $file, array $lengths, string $kind, bool $preview = false): \Generator
    {
        foreach ($lengths as $length) {
            $json = $file->fread($length);
            if (false === $json || \strlen($json) !== $length) {
                throw new \RuntimeException('Не удалось прочитать часть пакета 1С.');
            }
            $part = json_decode($json, false, 64, \JSON_THROW_ON_ERROR);
            if ($preview) {
                $part->sync_mode = 'reconcile_v1';
            }
            $documents = 'bank_statements' === $kind && !property_exists($part, 'documents') ? StatementV2::documents($part) : $part->documents;
            if ('invoices' === $kind && property_exists($part, 'coverage')) {
                // Частичный снимок прежней версии не подтверждает отмену по отсутствию.
                $documents[] = null;
            }
            yield $documents;
        }
    }
}

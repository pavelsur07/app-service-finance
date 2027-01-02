<?php

declare(strict_types=1);

namespace App\OneC\MessageHandler;

use App\Cash\Facade\CashFacade;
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
        private CashFacade $cash,
    ) {
    }

    public function __invoke(ImportPackage $message): void
    {
        // До чтения хранилища: его сбой не должен скрыть недоступность подключения.
        if ($this->em->wrapInTransaction(fn (): bool => $this->rejectUnavailable($message))) {
            return;
        }
        $db = $this->em->getConnection();
        $ids = [$message->connectionId, $message->packageId, $message->companyId];
        $parts = $db->fetchAllAssociative(<<<'SQL'
            SELECT p.part, p.kind, p.parts_total, p.storage_path, p.sha256, p.document_count
            FROM onec_package p JOIN onec_connection c ON c.id = p.connection_id
            WHERE p.connection_id = ? AND p.package_id = ? AND c.company_id = ?
            ORDER BY p.part
            SQL, $ids);
        if ([] === $parts || \count($parts) !== (int) $parts[0]['parts_total']) {
            return;
        }

        // Читаем хранилище до блокировки. В памяти одновременно только одна часть.
        $file = new \SplTempFileObject();
        $lengths = [];
        foreach ($parts as $part) {
            $bytes = gzdecode($this->storage->read($part['storage_path']), 10485760);
            if (false === $bytes || hash('sha256', $bytes) !== $part['sha256'] || $file->fwrite($bytes) !== \strlen($bytes)) {
                throw new \RuntimeException('Не удалось проверить и подготовить часть пакета 1С.');
            }
            $lengths[] = \strlen($bytes);
        }
        $file->rewind();
        $this->em->wrapInTransaction(function () use ($db, $file, $lengths, $ids, $message, $parts): void {
            if ('bank_statements' === $parts[0]['kind']) {
                // Компания — первая блокировка: закрытие периода ждёт commit выписки.
                $this->cash->lockFinancePeriodUntilCommit($message->companyId);
            }
            if ($this->rejectUnavailable($message)) {
                return;
            }
            $header = $db->fetchAssociative(<<<'SQL'
                SELECT p.*, c.base_id FROM onec_package p JOIN onec_connection c ON c.id = p.connection_id
                WHERE p.connection_id = ? AND p.package_id = ? AND c.company_id = ? AND c.status = 'connected'
                  AND p.part = 1 AND (p.import_result IS NULL OR p.import_result->>'code' IN ('processing_failed', 'connection_unavailable') OR CAST(? AS boolean))
                FOR KEY SHARE OF c FOR UPDATE OF p
                SQL, [...$ids, $message->reprocess ? 'true' : 'false']);
            if (false === $header) {
                return;
            }
            $allowed = $db->fetchFirstColumn('SELECT guid FROM onec_organization WHERE connection_id = ? AND export_allowed AND present FOR SHARE', [$message->connectionId]);
            $organizations = json_decode($header['organization_guids'] ?? '[]', true, flags: \JSON_THROW_ON_ERROR);
            if ([] === $organizations || [] !== array_diff($organizations, $allowed)) {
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
                $result = ($this->statements)($message, $header, $this->documents($file, $lengths, $header['kind']));
            }
            $db->executeStatement('UPDATE onec_package SET import_result = CAST(? AS jsonb) WHERE connection_id = ? AND package_id = ? AND part = 1',
                [json_encode($result, \JSON_THROW_ON_ERROR), $message->connectionId, $message->packageId]);
        });
    }

    /**
     * Подключение отключено или не поддерживается — пакет получает видимый отказ. Статус
     * держит блокировка до commit. queued_at снимается: повтор части после восстановления
     * подключения снова поставит пакет в очередь. Готовый результат не затирается.
     */
    private function rejectUnavailable(ImportPackage $message): bool
    {
        $db = $this->em->getConnection();
        $status = $db->fetchOne('SELECT status FROM onec_connection WHERE id = ? AND company_id = ? FOR KEY SHARE', [$message->connectionId, $message->companyId]);
        if (false === $status || 'connected' === $status) {
            return false;
        }
        $db->executeStatement(<<<'SQL'
            UPDATE onec_package SET queued_at = NULL,
                import_result = '{"error":"Подключение было недоступно во время обработки. Повторите отправку пакета.","code":"connection_unavailable"}'::jsonb
            WHERE connection_id = ? AND package_id = ? AND part = 1
                AND (import_result IS NULL OR import_result->>'code' IN ('processing_failed', 'connection_unavailable'))
            SQL, [$message->connectionId, $message->packageId]);

        return true;
    }

    /**
     * @param list<int> $lengths
     *
     * @return \Generator<int, list<mixed>>
     */
    private function documents(\SplTempFileObject $file, array $lengths, string $kind): \Generator
    {
        foreach ($lengths as $length) {
            $json = $file->fread($length);
            if (false === $json || \strlen($json) !== $length) {
                throw new \RuntimeException('Не удалось прочитать часть пакета 1С.');
            }
            $part = json_decode($json, false, 64, \JSON_THROW_ON_ERROR);
            $documents = 'bank_statements' === $kind && !property_exists($part, 'documents') ? StatementV2::documents($part) : $part->documents;
            if ('invoices' === $kind && property_exists($part, 'coverage')) {
                // Частичный снимок прежней версии не подтверждает отмену по отсутствию.
                $documents[] = null;
            }
            yield $documents;
        }
    }
}

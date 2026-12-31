<?php

declare(strict_types=1);

namespace App\OneC\Application;

use App\Company\Enum\CompanyModule;
use App\Company\Facade\CompanyModules;
use App\OneC\Exception\OneCApiException;
use App\OneC\Message\ImportPackage;
use App\Shared\Service\Storage\ObjectStorageInterface;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Приём части пакета: сырьё в объектное хранилище, метаданные в onec_package.
 * Ключ повтора — (подключение, package_id, part), держит unique-индекс.
 */
final readonly class ReceivePackageAction
{
    public function __construct(
        private CompanyModules $modules,
        private EntityManagerInterface $em,
        private ObjectStorageInterface $storage,
        private ClockInterface $clock,
        private RateLimiterFactory $onecPackagesLimiter,
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * @param callable(): string $readBody читает тело только после проверки токена и лимита
     *
     * @return array{accepted: true, package_id: string, part: int, status: string, duplicate: bool}
     */
    public function __invoke(#[\SensitiveParameter] string $token, callable $readBody, ?string $kind = null): array
    {
        $db = $this->em->getConnection();
        $tokenHash = hash('sha256', $token);
        $connection = $db->fetchAssociative('SELECT id, company_id, status, base_id, versions, reconcile_enabled FROM onec_connection WHERE token_hash = ?', [$tokenHash]);
        if (false === $connection) {
            throw new OneCApiException(401, 'invalid_token', 'Неверный токен подключения.');
        }
        if (\in_array(CompanyModule::ONEC->value, $this->modules->disabled($connection['company_id']), true)) {
            throw new OneCApiException(403, 'disabled', 'Модуль 1С отключён.');
        }
        if (!$this->onecPackagesLimiter->create($connection['id'])->consume()->isAccepted()) {
            throw new OneCApiException(429, 'rate_limited', 'Повторите отправку через минуту.');
        }
        $body = $readBody();
        $envelope = PackageEnvelope::parse($body, $kind);
        // Снимок «из будущего» навсегда выиграл бы у последующих выгрузок.
        if ($envelope->snapshotAt > $this->clock->now()->modify('+1 day')) {
            throw new OneCApiException(422, 'invalid_package', 'snapshot_at позже текущего времени больше чем на сутки: проверьте часы рабочей станции.');
        }
        self::assertAccepts($connection, $envelope);
        $sha256 = hash('sha256', $body);
        $existing = $this->existing($connection['id'], $envelope);
        if (null !== $existing) {
            $response = self::repeat($existing, $sha256, $envelope);
            $this->queueComplete($connection['company_id'], $connection['id'], $envelope);

            return $response;
        }
        self::assertMode($connection, $envelope);
        // До записи объекта, чтобы отклонённая часть не оставила сырья; повторно — под блокировкой.
        $this->assertSiblings($connection['id'], $envelope);
        $this->assertExportAllowed($connection['id'], $envelope);

        // Объект пишется до строки и вне транзакции: путь детерминирован (месяц —
        // из snapshot_at в UTC, одинакового во всех частях и повторах), гонка
        // повторов перезаписывает те же байты.
        $path = \sprintf('onec/%s/%s/%s/%s/%d-%s.json.gz', $connection['id'], $envelope->kind, $envelope->snapshotAt->format('Y/m'), $envelope->packageId, $envelope->part, $sha256);
        $this->storage->write($path, (string) gzencode($body));

        $inserted = $this->em->wrapInTransaction(function () use ($db, $connection, $tokenHash, $envelope, $sha256, $path, $body): bool {
            // Части одного подключения идут по очереди: строка подключения под
            // FOR NO KEY UPDATE (не FOR SHARE — тот с UPDATE last_success_at даёт
            // взаимную блокировку). Перевыпуск и отключение ждут её же.
            $locked = $db->fetchAssociative('SELECT status, base_id, versions, reconcile_enabled FROM onec_connection WHERE id = ? AND token_hash = ? FOR NO KEY UPDATE', [$connection['id'], $tokenHash]);
            if (false === $locked) {
                throw new OneCApiException(401, 'invalid_token', 'Неверный токен подключения.');
            }
            self::assertAccepts($locked, $envelope);
            self::assertMode($locked, $envelope);
            $this->assertSiblings($connection['id'], $envelope);
            // Галочку «Загружать» снимают под той же блокировкой подключения.
            $this->assertExportAllowed($connection['id'], $envelope);
            $now = $this->clock->now()->format('Y-m-d H:i:s');
            $id = $db->fetchOne(<<<'SQL'
                INSERT INTO onec_package (id, connection_id, package_id, part, parts_total, kind, period_from, period_to,
                    include_open_outside_period, processor_version, versions, warnings, document_count, storage_path,
                    sha256, byte_size, status, received_at, snapshot_at, organization_guids, balances, reconcile, snapshot_complete)
                VALUES (:id, :connection, :package, :part, :total, :kind, :from, :to, :open, :processor,
                    CAST(:versions AS jsonb), CAST(:warnings AS jsonb), :documents, :path, :sha, :size, 'stored', :now,
                    CAST(:snapshot AS timestamptz), CAST(:organizations AS jsonb), CAST(:balances AS jsonb), :reconcile, :complete)
                ON CONFLICT (connection_id, package_id, part) DO NOTHING
                RETURNING id
                SQL, [
                'id' => Uuid::uuid7()->toString(), 'connection' => $connection['id'], 'package' => $envelope->packageId,
                'part' => $envelope->part, 'total' => $envelope->partsTotal, 'kind' => $envelope->kind,
                'from' => $envelope->periodFrom, 'to' => $envelope->periodTo,
                'open' => $envelope->includeOpenOutsidePeriod ? 'true' : 'false', 'processor' => $envelope->processorVersion,
                'versions' => $locked['versions'], 'warnings' => json_encode($envelope->warnings, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
                'documents' => $envelope->documentCount, 'path' => $path, 'sha' => $sha256, 'size' => \strlen($body), 'now' => $now,
                'reconcile' => $envelope->reconcile ? 'true' : 'false',
                'complete' => null === $envelope->snapshotComplete ? null : ($envelope->snapshotComplete ? 'true' : 'false'),
                'snapshot' => $envelope->snapshotAt->format(\DATE_ATOM),
                'balances' => null === $envelope->balances ? null : json_encode($envelope->balances, \JSON_THROW_ON_ERROR),
                'organizations' => json_encode($envelope->organizationGuids, \JSON_THROW_ON_ERROR),
            ]);
            if (false === $id) {
                return false;
            }
            $db->executeStatement('UPDATE onec_connection SET last_success_at = ? WHERE id = ?', [$now, $connection['id']]);

            return true;
        });

        $this->queueComplete($connection['company_id'], $connection['id'], $envelope);
        if (!$inserted) {
            return self::repeat($this->existing($connection['id'], $envelope), $sha256, $envelope);
        }

        return ['accepted' => true, 'package_id' => $envelope->packageId, 'part' => $envelope->part, 'status' => 'stored', 'duplicate' => false];
    }

    /** @param array<string, mixed> $connection строка onec_connection: status, base_id */
    private static function assertAccepts(array $connection, PackageEnvelope $envelope): void
    {
        if (null !== $connection['base_id'] && $connection['base_id'] !== $envelope->baseId) {
            throw new OneCApiException(409, 'base_conflict', 'Подключение привязано к другой базе.');
        }
        if ('error' === $connection['status']) {
            throw new OneCApiException(422, 'unsupported', 'Конфигурация или обработка не поддерживается, см. ответ рукопожатия.');
        }
        if ('connected' !== $connection['status']) {
            throw new OneCApiException(409, 'base_conflict', 'Сначала выполните рукопожатие.');
        }
        $versions = json_decode($connection['versions'], true, flags: \JSON_THROW_ON_ERROR);
        if (($envelope->universal && !isset($versions['statement_schema_version'])) || (!$envelope->universal && isset($versions['statements_only']))) {
            throw new OneCApiException(422, 'unsupported', 'Проверьте версию выписок в рукопожатии.');
        }
    }

    /** @param array<string,mixed> $connection */
    private static function assertMode(array $connection, PackageEnvelope $envelope): void
    {
        if ($envelope->reconcile && (!$connection['reconcile_enabled']
            || 'reconcile_v1' !== (json_decode($connection['versions'], true, flags: \JSON_THROW_ON_ERROR)['statement_sync_mode'] ?? null))) {
            throw new OneCApiException(422, 'unsupported_sync_mode', 'Режим исправлений не согласован.');
        }
    }

    /** После commit. Если Redis недоступен, повтор запроса повторит постановку в очередь. */
    private function queueComplete(string $companyId, string $connectionId, PackageEnvelope $part): void
    {
        $db = $this->em->getConnection();
        $db->transactional(function () use ($db, $companyId, $connectionId, $part): void {
            $ids = [$connectionId, $part->packageId];
            if (!$db->fetchOne('SELECT 1 FROM onec_package WHERE connection_id = ? AND package_id = ? AND part = 1 AND queued_at IS NULL FOR UPDATE', $ids)
                || $part->partsTotal !== (int) $db->fetchOne('SELECT COUNT(*) FROM onec_package WHERE connection_id = ? AND package_id = ?', $ids)) {
                return;
            }
            $this->bus->dispatch(new ImportPackage($companyId, $connectionId, $part->packageId));
            $db->executeStatement('UPDATE onec_package SET queued_at = CURRENT_TIMESTAMP WHERE connection_id = ? AND package_id = ? AND part = 1', $ids);
        });
    }

    /** Части одной выгрузки совпадают по оболочке. */
    private function assertSiblings(string $connectionId, PackageEnvelope $envelope): void
    {
        $sibling = $this->em->getConnection()->fetchAssociative(
            'SELECT kind, period_from, period_to, include_open_outside_period, parts_total,
                snapshot_at IS NOT DISTINCT FROM CAST(? AS timestamptz) AS same_snapshot,
                organization_guids IS NOT DISTINCT FROM CAST(? AS jsonb) AS same_organizations,
                balances IS NOT DISTINCT FROM CAST(? AS jsonb) AS same_balances, processor_version, reconcile, snapshot_complete
            FROM onec_package WHERE connection_id = ? AND package_id = ? AND part <> ? LIMIT 1',
            [$envelope->snapshotAt->format(\DATE_ATOM), json_encode($envelope->organizationGuids, \JSON_THROW_ON_ERROR), null === $envelope->balances ? null : json_encode($envelope->balances, \JSON_THROW_ON_ERROR), $connectionId, $envelope->packageId, $envelope->part],
        );
        if (false !== $sibling && [$sibling['kind'], $sibling['period_from'], $sibling['period_to'], (bool) $sibling['include_open_outside_period'], (int) $sibling['parts_total'], (bool) $sibling['same_snapshot'], (bool) $sibling['same_organizations'], (bool) $sibling['same_balances'], $sibling['processor_version'], $sibling['reconcile'], $sibling['snapshot_complete']]
            !== [$envelope->kind, $envelope->periodFrom, $envelope->periodTo, $envelope->includeOpenOutsidePeriod, $envelope->partsTotal, true, true, true, $envelope->processorVersion, $envelope->reconcile, $envelope->snapshotComplete]) {
            throw self::conflict();
        }
    }

    /** Каждая организация выгрузки известна подключению и разрешена к загрузке владельцем. */
    private function assertExportAllowed(string $connectionId, PackageEnvelope $envelope): void
    {
        $allowed = $this->em->getConnection()->fetchFirstColumn(
            'SELECT CAST(guid AS text) FROM onec_organization WHERE connection_id = ? AND export_allowed AND guid IN (SELECT CAST(jsonb_array_elements_text(CAST(? AS jsonb)) AS uuid))',
            [$connectionId, json_encode($envelope->organizationGuids, \JSON_THROW_ON_ERROR)],
        );
        $denied = array_values(array_diff($envelope->organizationGuids, $allowed));
        if ([] !== $denied) {
            throw new OneCApiException(422, 'invalid_package', 'Загрузка не разрешена для организаций: '.implode(', ', $denied).'. Владелец включает «Загружать» в карточке подключения.');
        }
    }

    /** @return array<string, mixed>|null sha256, status */
    private function existing(string $connectionId, PackageEnvelope $envelope): ?array
    {
        $row = $this->em->getConnection()->fetchAssociative(
            'SELECT sha256, status, kind FROM onec_package WHERE connection_id = ? AND package_id = ? AND part = ?',
            [$connectionId, $envelope->packageId, $envelope->part],
        );

        return false === $row ? null : $row;
    }

    /**
     * @param array<string, mixed>|null $existing
     *
     * @return array{accepted: true, package_id: string, part: int, status: string, duplicate: true}
     */
    private static function repeat(?array $existing, string $sha256, PackageEnvelope $envelope): array
    {
        if (null === $existing || $existing['kind'] !== $envelope->kind || $existing['sha256'] !== $sha256) {
            throw self::conflict();
        }

        return ['accepted' => true, 'package_id' => $envelope->packageId, 'part' => $envelope->part, 'status' => (string) $existing['status'], 'duplicate' => true];
    }

    private static function conflict(): OneCApiException
    {
        return new OneCApiException(409, 'package_conflict', 'Часть с этим package_id уже принята с другим содержимым или оболочкой. Исправленная выгрузка получает новый package_id.');
    }
}

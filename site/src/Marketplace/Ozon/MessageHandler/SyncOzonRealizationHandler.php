<?php

declare(strict_types=1);

namespace App\Marketplace\Ozon\MessageHandler;

use App\Company\Entity\Company;
use App\Marketplace\Entity\MarketplaceConnection;
use App\Marketplace\Entity\MarketplaceFinancialReportSyncStatus;
use App\Marketplace\Entity\MarketplaceRawDocument;
use App\Marketplace\Enum\FinancialReportSyncMode;
use App\Marketplace\Enum\FinancialReportSyncStatus;
use App\Marketplace\Enum\MarketplaceType;
use App\Marketplace\Exception\MarketplaceApiException;
use App\Marketplace\Exception\MarketplaceAuthException;
use App\Marketplace\Exception\MarketplaceBadRequestException;
use App\Marketplace\Exception\MarketplaceInvalidApiResponseException;
use App\Marketplace\Exception\MarketplaceRateLimitException;
use App\Marketplace\Exception\MarketplaceTemporaryApiException;
use App\Marketplace\Message\ProcessOzonRealizationMessage;
use App\Marketplace\Message\SyncOzonRealizationMessage;
use App\Marketplace\Ozon\Application\Realization\OzonRealizationPollWindow;
use App\Marketplace\Ozon\Application\Realization\OzonRealizationReport;
use App\Marketplace\Ozon\Infrastructure\Api\OzonRealizationFetcher;
use App\Marketplace\Repository\MarketplaceFinancialReportSyncStatusRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Загрузка отчёта «Реализация» Ozon за месяц и ведение статуса пары «компания × месяц».
 *
 * Исход попытки фиксируется в `marketplace_financial_report_sync_statuses`, а не пробрасывается в Messenger:
 * повторы ведёт часовой опрос (`app:marketplace:ozon-realization-poll`), и два механизма повторов дали бы дубли запросов.
 * - пустой ответ или 4xx (отчёт ещё не сформирован) → `empty` + повтор через час;
 * - 429 → `failed` с `nextRetryAt` из Retry-After; 5xx/сеть → `failed` через 30 минут;
 * - 401/403 → `auth_failed` (терминально, чинится ключом);
 * - строки получены → документ сохранён (перезаписывается при повторной загрузке), `raw_loaded` + хеш строк.
 */
#[AsMessageHandler]
final class SyncOzonRealizationHandler
{
    private const LOCK_TTL_SECONDS = 300;
    private const DOCUMENT_TYPE = 'realization';
    private const NOT_READY_RETRY = 'PT1H';
    private const TEMPORARY_RETRY = 'PT30M';
    private const DEFAULT_RATE_LIMIT_RETRY_SECONDS = 900;
    private const MIN_RATE_LIMIT_RETRY_SECONDS = 60;
    private const MAX_RATE_LIMIT_RETRY_SECONDS = 3600;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly OzonRealizationFetcher $fetcher,
        private readonly MarketplaceFinancialReportSyncStatusRepository $statusRepository,
        private readonly MessageBusInterface $messageBus,
        private readonly LockFactory $lockFactory,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(SyncOzonRealizationMessage $message): void
    {
        $lockKey = sprintf(
            'ozon_realization_%s_%d_%02d',
            $message->companyId,
            $message->year,
            $message->month,
        );

        $lock = $this->lockFactory->createLock($lockKey, self::LOCK_TTL_SECONDS);

        if (!$lock->acquire()) {
            $this->logger->warning('Ozon realization sync already in progress, skipping', [
                'company_id' => $message->companyId,
                'year' => $message->year,
                'month' => $message->month,
            ]);

            return;
        }

        try {
            $this->process($message);
        } finally {
            $lock->release();
        }
    }

    private function process(SyncOzonRealizationMessage $message): void
    {
        $company = $this->em->find(Company::class, $message->companyId);
        if (!$company) {
            $this->logger->error('Company not found for Ozon realization sync', [
                'company_id' => $message->companyId,
            ]);

            return;
        }

        $connection = $this->em->find(MarketplaceConnection::class, $message->connectionId);
        if (!$connection) {
            $this->logger->error('MarketplaceConnection not found', [
                'connection_id' => $message->connectionId,
            ]);

            return;
        }

        if (!$connection->isActive()) {
            $this->logger->info('Connection is inactive, skipping', [
                'connection_id' => $message->connectionId,
            ]);

            return;
        }

        $year = $message->year;
        $month = $message->month;

        $status = $this->statusRepository->findOrCreateForDay(
            $message->connectionId,
            $message->companyId,
            MarketplaceType::OZON,
            OzonRealizationReport::REPORT_TYPE,
            OzonRealizationReport::apiEndpoint(),
            OzonRealizationReport::businessDate($year, $month),
        );
        // Хеш и статус прошлой загрузки нужны, чтобы не обрабатывать повторно тот же отчёт: markLoading() меняет статус,
        // а хеш и ссылку на документ сохраняет до нового markRawLoaded().
        $previousStatus = $status->getStatus();
        $previousHash = $status->getRowsHash();
        // Пара, уже получившая успех, не «разжалуется» неудачной перепроверкой (ручная загрузка, пустой ответ, сбой Ozon):
        // данные в учёте верны, а понижение статуса краснило бы гейт и заставляло опрос перезаливать месяц.
        $keepSuccess = FinancialReportSyncStatus::SUCCESS === $previousStatus;
        if (!$keepSuccess) {
            $status->markLoading($status->getMode() ?? FinancialReportSyncMode::MANUAL);
            $this->saveAndFlush($status);
        }

        $context = [
            'company_id' => $message->companyId,
            'year' => $year,
            'month' => $month,
            'attempt' => $status->getAttempts(),
        ];
        $this->logger->info('Ozon realization sync started', $context);

        try {
            $rawData = $this->fetcher->fetch($connection, $year, $month);
            $rows = $rawData['result']['rows'];

            if ([] === $rows) {
                $this->deferNotReady($status, $keepSuccess, $context, 'empty response');

                return;
            }

            $rawDocId = $this->storeDocument($company, $rawData, $rows, $year, $month);
            $hash = hash('sha256', json_encode($rows, \JSON_UNESCAPED_UNICODE) ?: '');

            if ($keepSuccess && $previousHash === $hash) {
                // Тот же отчёт уже обработан: статус не трогаем, строки не пересоздаём.
                $this->logger->info('Ozon realization unchanged since the last processing', $context + ['raw_doc_id' => $rawDocId]);

                return;
            }

            $status->markRawLoaded($rawDocId, count($rows), $hash);
            $this->saveAndFlush($status);

            $this->logger->info('Ozon realization raw document stored', $context + ['raw_doc_id' => $rawDocId, 'rows_count' => count($rows)]);

            $this->dispatchProcessing($status, $message, $rawDocId, $context);
        } catch (MarketplaceAuthException $e) {
            if (!$keepSuccess) {
                $status->markAuthFailed($e::class, $e->getMessage(), $e->getStatusCode(), $e->getResponseExcerpt());
                $this->saveAndFlush($status);
            }
            $this->logger->warning('Ozon realization sync: API key rejected', $context + ['http_status' => $e->getStatusCode()]);
        } catch (MarketplaceRateLimitException $e) {
            $seconds = min(self::MAX_RATE_LIMIT_RETRY_SECONDS, max(self::MIN_RATE_LIMIT_RETRY_SECONDS, $e->getRetryAfter() ?? self::DEFAULT_RATE_LIMIT_RETRY_SECONDS));
            if (!$keepSuccess) {
                $status->markFailedRetryable($e::class, $e->getMessage(), $e->getStatusCode(), $e->getResponseExcerpt(), $this->clock->now()->modify(sprintf('+%d seconds', $seconds)));
                $this->saveAndFlush($status);
            }
            $this->logger->warning('Ozon realization sync: rate limited, will retry', $context + ['retry_in_seconds' => $seconds]);
            $this->retryOutsideWindow($message, $e, $seconds * 1000);
        } catch (MarketplaceBadRequestException $e) {
            // Отчёт за месяц ещё не сформирован: Ozon отвечает ошибкой клиента. Это ожидание, а не сбой.
            $this->deferNotReady($status, $keepSuccess, $context, sprintf('HTTP %d', $e->getStatusCode()));
        } catch (MarketplaceTemporaryApiException|TransportExceptionInterface $e) {
            if (!$keepSuccess) {
                $this->markRetryable($status, $e, $this->clock->now()->add(new \DateInterval(self::TEMPORARY_RETRY)));
            }
            $this->logger->warning('Ozon realization sync: temporary failure, will retry', $context + ['error_class' => $e::class]);
            $this->retryOutsideWindow($message, $e, null);
        } catch (MarketplaceInvalidApiResponseException $e) {
            // Неизвестный формат отчёта повтором Messenger не чинится: инцидент виден сразу, данные месяца не тронуты.
            if (!$keepSuccess) {
                $this->markRetryable($status, $e, $this->clock->now()->add(new \DateInterval(self::NOT_READY_RETRY)));
            }
            $this->logger->error('Ozon realization report has an unexpected format', $context + ['error' => $e->getMessage()]);
        } catch (RecoverableMessageHandlingException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Неожиданное (в т.ч. баг кода): повтор ведёт опрос, а инцидент виден сразу и не теряется до конца окна.
            if (!$keepSuccess) {
                $this->markRetryable($status, $e, $this->clock->now()->add(new \DateInterval(self::NOT_READY_RETRY)));
            }
            $this->logger->error('Ozon realization sync failed', $context + ['error_class' => $e::class, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            $this->retryOutsideWindow($message, $e, null);
        }
    }

    /**
     * Повторы внутри окна ведёт часовой опрос; загрузка вне окна (ручная кнопка, `ozon-realization-sync --year --month`)
     * опросом не охвачена, поэтому сбой возвращается в Messenger и повторяется по его стратегии.
     */
    private function retryOutsideWindow(SyncOzonRealizationMessage $message, \Throwable $e, ?int $delayMs): void
    {
        $window = OzonRealizationPollWindow::at($this->clock->now());
        if (null !== $window && $window->reportYear === $message->year && $window->reportMonth === $message->month) {
            return;
        }

        throw new RecoverableMessageHandlingException($e::class, 0, $e, $delayMs);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function dispatchProcessing(MarketplaceFinancialReportSyncStatus $status, SyncOzonRealizationMessage $message, string $rawDocId, array $context): void
    {
        try {
            $this->messageBus->dispatch(new ProcessOzonRealizationMessage($message->companyId, $message->connectionId, $rawDocId, $message->year, $message->month));
        } catch (\Throwable $e) {
            // Без постановки пара осталась бы в raw_loaded, которую опрос не берёт: переводим в failed с повтором.
            $status->markFailedRetryable($e::class, mb_substr($e->getMessage(), 0, 300), null, null, $this->clock->now()->add(new \DateInterval('PT10M')));
            $this->saveAndFlush($status);
            $this->logger->warning('Ozon realization: processing could not be queued, will retry', $context + ['error_class' => $e::class]);
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private function deferNotReady(MarketplaceFinancialReportSyncStatus $status, bool $keepSuccess, array $context, string $reason): void
    {
        if ($keepSuccess) {
            $this->logger->info('Ozon realization is not available now, keeping the processed state', $context + ['reason' => $reason]);

            return;
        }

        $status->markEmpty();
        $status->scheduleNextRetryAt($this->clock->now()->add(new \DateInterval(self::NOT_READY_RETRY)));
        $this->saveAndFlush($status);

        $this->logger->info('Ozon realization is not ready yet, will retry', $context + ['reason' => $reason]);
    }

    private function markRetryable(MarketplaceFinancialReportSyncStatus $status, \Throwable $e, \DateTimeImmutable $nextRetryAt): void
    {
        $statusCode = $e instanceof MarketplaceApiException ? $e->getStatusCode() : null;
        $excerpt = $e instanceof MarketplaceApiException ? $e->getResponseExcerpt() : null;

        $status->markFailedRetryable($e::class, mb_substr($e->getMessage(), 0, 300), $statusCode, $excerpt, $nextRetryAt);
        $this->saveAndFlush($status);
    }

    private function saveAndFlush(MarketplaceFinancialReportSyncStatus $status): void
    {
        $this->statusRepository->save($status);
        $this->em->flush();
    }

    /**
     * Сохраняет документ отчёта за месяц; повторная загрузка перезаписывает прежний (данные могли измениться).
     *
     * @param array<string, mixed> $rawData
     * @param array<mixed> $rows
     */
    private function storeDocument(Company $company, array $rawData, array $rows, int $year, int $month): string
    {
        $periodFrom = new \DateTimeImmutable(sprintf('%d-%02d-01', $year, $month));
        $periodTo = $periodFrom->modify('last day of this month');

        $existing = $this->em->getRepository(MarketplaceRawDocument::class)->findOneBy([
            'company' => $company,
            'marketplace' => MarketplaceType::OZON,
            'documentType' => self::DOCUMENT_TYPE,
            'periodFrom' => $periodFrom,
        ]);

        if ($existing instanceof MarketplaceRawDocument) {
            $existing->setRawData($rawData);
            $existing->setRecordsCount(count($rows));
            $existing->setSyncNotes(null);
            // Время загрузки обновляется: по нему гейт «загружена больше суток назад, но не применена» отсчитывает срок.
            $existing->touchSyncedAt($this->clock->now());
            $this->em->flush();

            return (string) $existing->getId();
        }

        $rawDoc = new MarketplaceRawDocument(
            Uuid::uuid4()->toString(),
            $company,
            MarketplaceType::OZON,
            self::DOCUMENT_TYPE,
        );
        $rawDoc->setPeriodFrom($periodFrom);
        $rawDoc->setPeriodTo($periodTo);
        $rawDoc->setApiEndpoint(OzonRealizationReport::apiEndpoint());
        $rawDoc->setRawData($rawData);
        $rawDoc->setRecordsCount(count($rows));

        $this->em->persist($rawDoc);
        $this->em->flush();

        return (string) $rawDoc->getId();
    }
}

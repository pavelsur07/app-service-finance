<?php

declare(strict_types=1);

namespace App\Marketplace\Wildberries\Application\FinancialReport;

use App\Marketplace\Enum\FinancialReportSyncMode;
use App\Marketplace\Enum\FinancialReportSyncStatus;
use App\Marketplace\Enum\MarketplaceType;
use App\Marketplace\Message\ProcessDayReportMessage;
use App\Marketplace\Message\SyncWbFinancialReportDayMessage;
use App\Marketplace\Repository\MarketplaceFinancialReportSyncStatusLookupInterface;
use App\Marketplace\Wildberries\Infrastructure\Query\ActiveWbConnectionsQuery;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

final class WbFinancialReportSyncPlanner implements WbFinancialReportSyncPlannerInterface
{
    private const REPORT_TYPE = 'sales_report';
    /** Совпадает с --refresh-days-back в cron оркестратора. */
    private const DEFAULT_RECOVERY_DAYS_BACK = 14;
    private const API_ENDPOINT = 'wildberries::finance-sales-reports-detailed';

    public function __construct(
        private readonly ActiveWbConnectionsQuery $activeWbConnectionsQuery,
        private readonly WbFinancialReportPeriodResolver $periodResolver,
        private readonly MarketplaceFinancialReportSyncStatusLookupInterface $syncStatusRepository,
        private readonly MessageBusInterface $messageBus,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function planDaily(?string $companyId = null, ?string $connectionId = null, bool $force = false): int
    {
        $day = $this->periodResolver->yesterday();

        return $this->planForDays(
            $this->activeConnections($companyId, $connectionId),
            [$day],
            FinancialReportSyncMode::DAILY,
            $force,
        );
    }

    public function planRefresh14Days(?string $companyId = null, ?string $connectionId = null, int $maxDays = 1): int
    {
        return $this->planRefreshRecentDays($companyId, $connectionId, 14, $maxDays);
    }

    public function planRefreshRecentDays(?string $companyId = null, ?string $connectionId = null, int $daysBack = 2, int $maxDays = 1): int
    {
        if ($maxDays <= 0 || $daysBack <= 0) {
            return 0;
        }

        $dispatched = 0;
        $days = $this->periodResolver->lastDays($daysBack);
        $from = $days[0];
        $to = $days[array_key_last($days)];
        $now = $this->clock->now();

        foreach ($this->activeConnections($companyId, $connectionId) as $connection) {
            $statuses = $this->syncStatusRepository->findStatusesForDateRange(
                $connection['company_id'],
                $connection['connection_id'],
                MarketplaceType::WILDBERRIES,
                self::REPORT_TYPE,
                $from,
                $to,
            );
            // На день существует ровно одна строка статуса (уникальный индекс
            // company+marketplace+report_type+business_date), а её mode переписывается
            // каждым новым запуском. Поэтому «есть ли у дня daily-строка» после первого
            // refresh проверить нельзя: скользящее окно смотрит на статус дня, а не на mode.
            $statusByDay = [];
            foreach ($statuses as $statusEntity) {
                $statusByDay[$statusEntity->getBusinessDate()->format('Y-m-d')] = $statusEntity;
            }

            $retryDue = [];
            $success = [];

            foreach ($days as $day) {
                $dayKey = $day->format('Y-m-d');
                $statusEntity = $statusByDay[$dayKey] ?? null;
                if (null === $statusEntity) {
                    // День без строки — зона planMissing, refresh его не создаёт.
                    continue;
                }

                $status = $statusEntity->getStatus();
                if (\in_array($status, [FinancialReportSyncStatus::LOADING, FinancialReportSyncStatus::PROCESSING], true)) {
                    continue;
                }

                if (\in_array($status, [FinancialReportSyncStatus::QUEUED, FinancialReportSyncStatus::FAILED], true)) {
                    // Повтор неудачного refresh; сбои других режимов ведёт planDueRetry.
                    if (FinancialReportSyncMode::REFRESH_14D !== $statusEntity->getMode()) {
                        continue;
                    }

                    if (null !== $statusEntity->getNextRetryAt() && $statusEntity->getNextRetryAt() > $now) {
                        continue;
                    }

                    if (FinancialReportSyncStatus::QUEUED === $status && null === $statusEntity->getNextRetryAt()) {
                        continue;
                    }

                    $retryDue[] = $day;
                    continue;
                }

                if (\in_array($status, [FinancialReportSyncStatus::SUCCESS, FinancialReportSyncStatus::EMPTY], true)) {
                    $success[] = [
                        'day' => $day,
                        'updated_at' => $statusEntity->getUpdatedAt() ?? new \DateTimeImmutable('9999-12-31T00:00:00+00:00'),
                    ];
                }
            }

            usort($success, static function (array $a, array $b): int {
                $timestampCompare = $a['updated_at']->getTimestamp() <=> $b['updated_at']->getTimestamp();
                if (0 !== $timestampCompare) {
                    return $timestampCompare;
                }

                return $a['day']->getTimestamp() <=> $b['day']->getTimestamp();
            });

            $successDays = array_map(static fn (array $item): \DateTimeImmutable => $item['day'], $success);

            $scheduledForConnection = 0;
            foreach (array_merge($retryDue, $successDays) as $day) {
                if ($scheduledForConnection >= $maxDays) {
                    break;
                }

                if (!$this->claimAndDispatch($connection['company_id'], $connection['connection_id'], $day, FinancialReportSyncMode::REFRESH_14D, true)) {
                    continue;
                }

                ++$dispatched;
                ++$scheduledForConnection;
            }
        }

        return $dispatched;
    }

    public function planDueRetry(?string $companyId = null, ?string $connectionId = null, int $maxDays = 1, ?\DateTimeImmutable $from = null, ?\DateTimeImmutable $to = null): int
    {
        if ($maxDays <= 0) {
            return 0;
        }

        $dispatched = 0;
        $from ??= $this->periodResolver->currentYearStart();
        $to ??= $this->periodResolver->yesterday();
        $now = $this->clock->now();

        foreach ($this->activeConnections($companyId, $connectionId) as $connection) {
            $retryItems = $this->syncStatusRepository->findRetryDueDays(
                $connection['company_id'],
                $connection['connection_id'],
                MarketplaceType::WILDBERRIES,
                self::REPORT_TYPE,
                $from,
                $to,
                $now,
                $maxDays,
            );

            $scheduledForConnection = 0;
            foreach ($retryItems as $retryItem) {
                if ($scheduledForConnection >= $maxDays) {
                    break;
                }

                if (!$this->claimAndDispatch(
                    $connection['company_id'],
                    $connection['connection_id'],
                    $retryItem['business_date'],
                    $retryItem['mode'],
                    false,
                    $retryItem['status'] ?? null,
                )) {
                    continue;
                }

                ++$dispatched;
                ++$scheduledForConnection;
            }
        }

        return $dispatched;
    }

    public function planEmptyRefresh(
        ?string $companyId = null,
        ?string $connectionId = null,
        int $maxDays = 1,
        ?\DateTimeImmutable $from = null,
        ?\DateTimeImmutable $to = null,
        int $maxAttempts = 5,
    ): int {
        if ($maxDays <= 0 || $maxAttempts <= 0) {
            return 0;
        }

        $dispatched = 0;
        $from ??= $this->periodResolver->recoveryWindowStart(self::DEFAULT_RECOVERY_DAYS_BACK);
        $to ??= $this->periodResolver->yesterday();

        foreach ($this->activeConnections($companyId, $connectionId) as $connection) {
            $statuses = $this->syncStatusRepository->findStatusesForDateRange(
                $connection['company_id'],
                $connection['connection_id'],
                MarketplaceType::WILDBERRIES,
                self::REPORT_TYPE,
                $from,
                $to,
            );

            $emptyDays = [];
            foreach ($statuses as $status) {
                if (FinancialReportSyncStatus::EMPTY !== $status->getStatus() || $status->getAttempts() >= $maxAttempts) {
                    continue;
                }

                $emptyDays[] = [
                    'day' => $status->getBusinessDate(),
                    'updated_at' => $status->getUpdatedAt(),
                ];
            }

            usort($emptyDays, static function (array $a, array $b): int {
                $updatedAtCompare = $a['updated_at']->getTimestamp() <=> $b['updated_at']->getTimestamp();
                if (0 !== $updatedAtCompare) {
                    return $updatedAtCompare;
                }

                return $a['day']->getTimestamp() <=> $b['day']->getTimestamp();
            });

            $scheduledForConnection = 0;
            foreach ($emptyDays as $emptyDay) {
                if ($scheduledForConnection >= $maxDays) {
                    break;
                }

                $day = $emptyDay['day'];
                if (!$this->claimAndDispatch($connection['company_id'], $connection['connection_id'], $day, FinancialReportSyncMode::REFRESH_14D, true)) {
                    continue;
                }

                ++$dispatched;
                ++$scheduledForConnection;
            }
        }

        return $dispatched;
    }

    /**
     * @deprecated Use planRangeLimited() from console commands. planRange() schedules full explicit range without dispatch limit.
     */
    public function planRange(
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        FinancialReportSyncMode $mode,
        ?string $companyId = null,
        ?string $connectionId = null,
        bool $forceRefresh = false,
    ): int {
        return $this->planForDays(
            $this->activeConnections($companyId, $connectionId),
            $this->periodResolver->daysBetween($from, $to),
            $mode,
            $forceRefresh,
        );
    }

    public function planRangeLimited(
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        FinancialReportSyncMode $mode,
        int $maxDays,
        ?string $companyId = null,
        ?string $connectionId = null,
        bool $forceRefresh = false,
    ): WbFinancialReportSyncPlanResult {
        if ($maxDays <= 0) {
            return new WbFinancialReportSyncPlanResult(0, 0, 0, 0, 0);
        }

        $candidates = $this->buildRangeCandidates(
            $this->activeConnections($companyId, $connectionId),
            $this->periodResolver->daysBetween($from, $to),
        );
        $candidatesCount = count($candidates);
        $attempted = 0;
        $dispatched = 0;

        foreach ($candidates as $candidate) {
            ++$attempted;

            if (!$this->claimAndDispatch(
                $candidate['company_id'],
                $candidate['connection_id'],
                $candidate['day'],
                $mode,
                $forceRefresh,
            )) {
                continue;
            }

            ++$dispatched;
            if ($dispatched >= $maxDays) {
                break;
            }
        }

        return new WbFinancialReportSyncPlanResult(
            $candidatesCount,
            $maxDays,
            $attempted,
            $dispatched,
            $dispatched >= $maxDays ? max(0, $candidatesCount - $attempted) : 0,
        );
    }

    public function planMissing(?string $companyId = null, ?string $connectionId = null, int $maxDays = 14, ?\DateTimeImmutable $from = null, ?\DateTimeImmutable $to = null): int
    {
        if ($maxDays <= 0) {
            return 0;
        }

        $dispatched = 0;
        $from ??= $this->periodResolver->currentYearStart();
        $to ??= $this->periodResolver->yesterday();
        $allDays = $this->periodResolver->daysBetween($from, $to);
        $now = $this->clock->now();

        foreach ($this->activeConnections($companyId, $connectionId) as $connection) {
            $statuses = $this->syncStatusRepository->findStatusesForDateRange(
                $connection['company_id'],
                $connection['connection_id'],
                MarketplaceType::WILDBERRIES,
                self::REPORT_TYPE,
                $from,
                $to,
            );

            $knownDays = [];
            foreach ($statuses as $status) {
                $knownDays[$status->getBusinessDate()->format('Y-m-d')] = true;
            }

            $retryDueItems = $this->syncStatusRepository->findRetryDueDays(
                $connection['company_id'],
                $connection['connection_id'],
                MarketplaceType::WILDBERRIES,
                self::REPORT_TYPE,
                $from,
                $to,
                $now,
                $maxDays,
            );

            $scheduledDays = [];
            foreach ($retryDueItems as $retryItem) {
                $day = $retryItem['business_date'];
                $scheduledDays[$day->format('Y-m-d')] = $retryItem;
            }

            if (count($scheduledDays) < $maxDays) {
                foreach ($allDays as $day) {
                    $dayKey = $day->format('Y-m-d');
                    if (isset($knownDays[$dayKey]) || isset($scheduledDays[$dayKey])) {
                        continue;
                    }

                    $scheduledDays[$dayKey] = ['business_date' => $day, 'mode' => FinancialReportSyncMode::MISSING];
                    if (count($scheduledDays) >= $maxDays) {
                        break;
                    }
                }
            }

            ksort($scheduledDays);
            foreach ($scheduledDays as $retryItem) {
                if (!$this->claimAndDispatch(
                    $connection['company_id'],
                    $connection['connection_id'],
                    $retryItem['business_date'],
                    $retryItem['mode'],
                    false,
                    $retryItem['status'] ?? null,
                )) {
                    continue;
                }

                ++$dispatched;
            }
        }

        return $dispatched;
    }

    public function planInitial(?string $companyId = null, ?string $connectionId = null, ?\DateTimeImmutable $startFrom = null, int $maxDays = 1): int
    {
        if ($maxDays <= 0) {
            return 0;
        }

        $start = $startFrom ?? $this->periodResolver->currentYearStart();

        return $this->planForDays(
            $this->activeConnections($companyId, $connectionId),
            $this->periodResolver->daysBetween($start, $this->periodResolver->yesterday()),
            FinancialReportSyncMode::INITIAL,
            false,
            $maxDays,
        );
    }

    /**
     * @return list<array{id: string, company_id: string, connection_id: string}>
     */
    private function activeConnections(?string $companyId, ?string $connectionId): array
    {
        $connections = $this->activeWbConnectionsQuery->executeSyncable($companyId, $connectionId);

        return array_values(array_filter(
            $connections,
            static fn (array $connection): bool => (null === $companyId || $connection['company_id'] === $companyId)
                && (null === $connectionId || $connection['connection_id'] === $connectionId),
        ));
    }

    /** @param list<array{id: string, company_id: string, connection_id: string}> $connections
     * @param list<\DateTimeImmutable> $days
     *
     * @return list<array{company_id: string, connection_id: string, day: \DateTimeImmutable}>
     */
    private function buildRangeCandidates(array $connections, array $days): array
    {
        $candidates = [];
        foreach ($days as $day) {
            foreach ($connections as $connection) {
                $candidates[] = [
                    'company_id' => $connection['company_id'],
                    'connection_id' => $connection['connection_id'],
                    'day' => $day,
                ];
            }
        }

        usort($candidates, static function (array $a, array $b): int {
            $dateCompare = $a['day']->getTimestamp() <=> $b['day']->getTimestamp();
            if (0 !== $dateCompare) {
                return $dateCompare;
            }

            $companyCompare = $a['company_id'] <=> $b['company_id'];
            if (0 !== $companyCompare) {
                return $companyCompare;
            }

            return $a['connection_id'] <=> $b['connection_id'];
        });

        return $candidates;
    }

    /** @param list<array{id: string, company_id: string, connection_id: string}> $connections
     * @param list<\DateTimeImmutable> $days
     */
    private function planForDays(
        array $connections,
        array $days,
        FinancialReportSyncMode $mode,
        bool $forceRefresh,
        ?int $maxDaysPerConnection = null,
    ): int {
        $dispatched = 0;

        foreach ($connections as $connection) {
            $scheduledForConnection = 0;

            foreach ($days as $day) {
                if (null !== $maxDaysPerConnection && $scheduledForConnection >= $maxDaysPerConnection) {
                    break;
                }

                if (!$this->claimAndDispatch($connection['company_id'], $connection['connection_id'], $day, $mode, $forceRefresh)) {
                    continue;
                }

                ++$dispatched;
                ++$scheduledForConnection;
            }
        }

        return $dispatched;
    }

    private function claimAndDispatch(string $companyId, string $connectionId, \DateTimeImmutable $day, FinancialReportSyncMode $mode, bool $forceRefresh, ?FinancialReportSyncStatus $dueStatus = null): bool
    {
        // День из retry-выборки со статусом RAW_LOADED/PROCESSING уже старше порога: raw загружен,
        // pipeline обработки не завершился. claimForQueue() такие дни не отдаёт (R-01), поэтому
        // они идут по отдельному восстановлению; свежий PROCESSING сюда не попадает.
        if (\in_array($dueStatus, [FinancialReportSyncStatus::RAW_LOADED, FinancialReportSyncStatus::PROCESSING], true)) {
            return $this->reclaimAndDispatch($companyId, $connectionId, $day, $mode);
        }

        $status = $this->syncStatusRepository->claimForQueue(
            $connectionId,
            $companyId,
            MarketplaceType::WILDBERRIES,
            self::REPORT_TYPE,
            self::API_ENDPOINT,
            $day,
            $mode,
            $forceRefresh,
            $this->clock->now(),
        );

        if (null === $status) {
            return false;
        }

        $this->dispatch($companyId, $connectionId, $day, $mode, $forceRefresh, $status->getNextRrdId() ?? 0, $status->getStagingRawDocumentId());

        return true;
    }

    private function reclaimAndDispatch(string $companyId, string $connectionId, \DateTimeImmutable $day, FinancialReportSyncMode $mode): bool
    {
        $now = $this->clock->now();
        $reclaim = $this->syncStatusRepository->reclaimStaleProcessing(
            $connectionId,
            $companyId,
            MarketplaceType::WILDBERRIES,
            self::REPORT_TYPE,
            self::API_ENDPOINT,
            $day,
            $mode,
            $now,
        );

        if (null === $reclaim) {
            return false;
        }

        $status = $reclaim['status'];
        $rawDocumentId = $status->getRawDocumentId();
        $statusMode = $status->getMode();

        $this->logger->warning('WB day reclaimed: processing did not finish within the stale threshold.', [
            'company_id' => $companyId,
            'connection_id' => $connectionId,
            'sync_status_id' => $status->getId(),
            'business_date' => $day->format('Y-m-d'),
            'previous_status' => $reclaim['previous_status']->value,
            'previous_updated_at' => $reclaim['previous_updated_at']->format(\DATE_ATOM),
            'age_seconds' => $now->getTimestamp() - $reclaim['previous_updated_at']->getTimestamp(),
            'raw_document_id' => $rawDocumentId,
            'action' => $reclaim['reprocess'] ? 'reprocess_raw_document' : 'resync_day',
        ]);

        if ($reclaim['reprocess'] && null !== $rawDocumentId && null !== $statusMode) {
            // Повторная загрузка из API не нужна и небезопасна: raw уже в работе у pipeline,
            // повторный append задвоил бы строки многостраничного дня. ProcessDayReportHandler
            // идемпотентен: сбрасывает шаги и заново ставит sales/returns/costs.
            $this->messageBus->dispatch(new ProcessDayReportMessage(
                companyId: $companyId,
                rawDocumentId: $rawDocumentId,
                forceRefresh: false,
                syncStatusId: $status->getId(),
                connectionId: $connectionId,
                marketplace: MarketplaceType::WILDBERRIES->value,
                reportType: self::REPORT_TYPE,
                mode: $statusMode->value,
                businessDate: $day->format('Y-m-d'),
            ));

            return true;
        }

        $this->dispatch($companyId, $connectionId, $day, $mode, false, $status->getNextRrdId() ?? 0, $status->getStagingRawDocumentId());

        return true;
    }

    private function dispatch(string $companyId, string $connectionId, \DateTimeImmutable $day, FinancialReportSyncMode $mode, bool $forceRefresh, int $rrdId = 0, ?string $rawDocumentId = null): void
    {
        $this->messageBus->dispatch(new SyncWbFinancialReportDayMessage(
            $companyId,
            $connectionId,
            $day->format('Y-m-d'),
            $mode->value,
            $forceRefresh,
            $rrdId,
            $rawDocumentId,
        ));
    }
}

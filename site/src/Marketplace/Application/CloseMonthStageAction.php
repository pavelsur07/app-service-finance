<?php

declare(strict_types=1);

namespace App\Marketplace\Application;

use App\Finance\Enum\PLDocumentSource;
use App\Finance\Enum\PLDocumentStream;
use App\Finance\Facade\FinanceFacade;
use App\Marketplace\Application\Command\CloseMonthStageCommand;
use App\Marketplace\Application\Command\PreflightMonthCloseCommand;
use App\Marketplace\Application\DTO\PreflightResult;
use App\Marketplace\Application\Service\MarketplacePeriodIntegrityChecker;
use App\Marketplace\Application\Source\MarketplaceDataSourceInterface;
use App\Marketplace\DTO\PLEntryDTO;
use App\Marketplace\Enum\CloseStage;
use App\Marketplace\Enum\MarketplaceConnectionType;
use App\Marketplace\Enum\MarketplaceType;
use App\Marketplace\Exception\NothingToCloseException;
use App\Marketplace\Infrastructure\Query\MonthCloseAdvisoryLockQuery;
use App\Marketplace\Infrastructure\Query\UnprocessedCostsQuery;
use App\Marketplace\Repository\MarketplaceConnectionRepository;
use App\Marketplace\Repository\MarketplaceMonthCloseRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;

/**
 * Оркестратор закрытия одного этапа месяца.
 *
 * Поток:
 *   1. Повторный Preflight (защита от race condition)
 *   2. Найти или создать MarketplaceMonthClose
 *   3. Для каждого Source этапа — агрегировать → создать PLDocument → пометить обработанными
 *   4. [COSTS only] Контрольная сумма — сверить PLDocument с marketplace_costs
 *   5. [финальное закрытие] Инвариант целостности (R-04 / M-01): после привязки источники
 *      этапа не должны находить подходящих необработанных строк, а дни периода по-прежнему
 *      должны быть готовы — иначе откат всей транзакции
 *   6. Закрыть этап в MarketplaceMonthClose
 *
 * Не использует ActiveCompanyService — companyId через Command.
 * Worker-safe.
 */
final class CloseMonthStageAction
{
    /** @param iterable<MarketplaceDataSourceInterface> $dataSources */
    public function __construct(
        private readonly MonthClosePreflightAction $preflightAction,
        private readonly MarketplaceMonthCloseRepository $monthCloseRepository,
        private readonly MarketplaceConnectionRepository $connectionRepository,
        private readonly FinanceFacade $financeFacade,
        private readonly UnprocessedCostsQuery $unprocessedCostsQuery,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
        private readonly iterable $dataSources,
        private readonly MonthCloseAdvisoryLockQuery $monthCloseLock,
        private readonly MarketplacePeriodIntegrityChecker $integrityChecker,
    ) {
    }

    /**
     * @return array{monthCloseId: string, plDocumentIds: string[], preflightResult: PreflightResult}
     *
     * @throws \DomainException если preflight не пройден
     */
    public function __invoke(CloseMonthStageCommand $command): array
    {
        // Оборачиваем весь pipeline в одну Doctrine-транзакцию:
        // save PLDocument (ORM), PLRegister-пересчёт (тот же EM),
        // MarkProcessedQuery::markCosts (DBAL Connection того же EM).
        // При любом throw — автоматический rollback, ничего не коммитится,
        // ретраи Messenger стартуют с чистого состояния БД.
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            // Тот же замок, что берёт замена строк перезагруженного дня: иначе
            // закрытие соберёт документ по прежним строкам, а замена
            // закоммитится после него, и документ ОПиУ останется расходиться с
            // источником навсегда. Блокировка транзакционная и снимется сама.
            $this->monthCloseLock->lock(
                $command->companyId,
                MarketplaceType::from($command->marketplace),
                $command->year,
                $command->month,
            );

            $result = $this->doInvoke($command);
            $connection->commit();

            return $result;
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            $this->entityManager->clear();

            throw $e;
        }
    }

    /**
     * @return array{monthCloseId: string, plDocumentIds: string[], preflightResult: PreflightResult}
     */
    private function doInvoke(CloseMonthStageCommand $command): array
    {
        $stage = CloseStage::from($command->stage);
        $marketplace = MarketplaceType::from($command->marketplace);

        $periodFrom = sprintf('%d-%02d-01', $command->year, $command->month);
        $periodTo = (new \DateTimeImmutable($periodFrom))->modify('last day of this month')->format('Y-m-d');

        // Один таймстемп на всё закрытие — у всех операций предварительного
        // документа одинаковая метка времени, чтобы их можно было сгруппировать
        // и отличить от финального закрытия.
        $closedAt = new \DateTimeImmutable();

        $this->logger->info('[MonthClose] Stage close started', [
            'company_id' => $command->companyId,
            'marketplace' => $command->marketplace,
            'year' => $command->year,
            'month' => $command->month,
            'stage' => $command->stage,
            'preliminary' => $command->preliminary,
        ]);

        // 1. Повторный Preflight
        $preflightResult = ($this->preflightAction)(new PreflightMonthCloseCommand(
            companyId: $command->companyId,
            marketplace: $command->marketplace,
            year: $command->year,
            month: $command->month,
            stage: $stage,
            preliminary: $command->preliminary,
        ));

        if (!$preflightResult->canClose()) {
            $this->logger->warning('[MonthClose] Close blocked by preflight', [
                'company_id' => $command->companyId,
                'marketplace' => $command->marketplace,
                'period' => sprintf('%s..%s', $periodFrom, $periodTo),
                'stage' => $command->stage,
                'blocking_checks' => array_map(
                    static fn ($c): array => ['check' => $c->key, 'count' => is_scalar($c->value) ? $c->value : null],
                    $preflightResult->getErrors(),
                ),
            ]);

            $errors = implode('; ', array_map(
                static fn ($c) => $c->message,
                $preflightResult->getErrors(),
            ));
            throw new \DomainException('Закрытие невозможно: '.$errors);
        }

        // 2. Найти или создать запись закрытия
        $monthClose = $this->monthCloseRepository->findByPeriod(
            $command->companyId,
            $marketplace,
            $command->year,
            $command->month,
        );

        if (null === $monthClose) {
            $monthClose = new \App\Marketplace\Entity\MarketplaceMonthClose(
                Uuid::uuid4()->toString(),
                $command->companyId,
                $marketplace,
                $command->year,
                $command->month,
            );
        }

        // 3. Собрать entries со всех Source-ов этапа → один PLDocument
        $plDocumentIds = [];
        $source = $this->resolveSource($marketplace);
        $stream = $this->resolveStream($stage);
        $allPlEntries = [];
        $sourcesUsed = [];

        // Читаем проект ОПиУ из настроек подключения маркетплейса
        $projectDirectionId = null;
        $connection = $this->connectionRepository->findByCompanyIdAndMarketplace(
            $command->companyId,
            $marketplace,
            MarketplaceConnectionType::SELLER,
        );
        if (null !== $connection) {
            $projectDirectionId = $connection->getProjectDirectionId();
        }

        foreach ($this->getSourcesForStage($stage, $marketplace) as $dataSource) {
            $entries = $dataSource->getUnprocessedEntries(
                $command->companyId,
                $command->marketplace,
                $periodFrom,
                $periodTo,
                $command->preliminary,
            );

            if (empty($entries)) {
                $this->logger->info('[MonthClose] No entries for source', [
                    'source' => $dataSource->getSourceId(),
                ]);
                continue;
            }

            foreach ($entries as $row) {
                $description = $row['description_template'] ?? $row['description'] ?? $dataSource->getLabel();
                if ($command->preliminary) {
                    $description = sprintf(
                        '[Оперативное закрытие %s] %s',
                        $closedAt->format('d.m.Y H:i'),
                        $description,
                    );
                }

                $allPlEntries[] = new PLEntryDTO(
                    plCategoryId: $row['pl_category_id'],
                    projectId: $row['project_direction_id'] ?? $projectDirectionId,
                    amount: $row['total_amount'],
                    periodDate: $periodTo,
                    description: $description,
                    isNegative: (bool) ($row['is_negative'] ?? false),
                    sortOrder: (int) ($row['sort_order'] ?? 0),
                );
            }

            $sourcesUsed[] = $dataSource;

            $this->logger->info('[MonthClose] Entries collected from source', [
                'source' => $dataSource->getSourceId(),
                'entries' => count($entries),
            ]);
        }

        if ([] === $allPlEntries) {
            throw new NothingToCloseException();
        }

        if (CloseStage::COSTS === $stage && in_array($marketplace, [MarketplaceType::OZON, MarketplaceType::WILDBERRIES], true)
            && (null === $projectDirectionId || '' === $projectDirectionId)) {
            throw new \DomainException('Не задано направление ОПиУ подключения продавца.');
        }

        // Создаём один документ для всех Source-ов этапа
        if (!empty($allPlEntries)) {
            // Контрольная сумма ДО создания документа (только для COSTS).
            // Флаг $preliminary передаётся чтобы контрольная сумма и execute()
            // считались на одном подмножестве строк — иначе в preliminary-режиме
            // исключение нераспознанных затрат (PreliminaryCostFilter) создаёт дельту и бросает RuntimeException.
            $controlSumBefore = null;
            if (CloseStage::COSTS === $stage) {
                $controlSumBefore = $this->unprocessedCostsQuery->getControlSum(
                    $command->companyId,
                    $command->marketplace,
                    $periodFrom,
                    $periodTo,
                    $command->preliminary,
                );
            }

            $documentId = $this->financeFacade->createPLDocument(
                companyId: $command->companyId,
                source: $source,
                stream: $stream,
                periodFrom: $periodFrom,
                periodTo: $periodTo,
                entries: $allPlEntries,
                projectDirectionId: $projectDirectionId,
            );

            // Помечаем обработанными все Source-ы
            foreach ($sourcesUsed as $dataSource) {
                try {
                    $dataSource->markProcessed(
                        $command->companyId,
                        $command->marketplace,
                        $documentId,
                        $periodFrom,
                        $periodTo,
                        $command->preliminary,
                    );
                } catch (\Throwable $e) {
                    $this->logger->error('[MonthClose] markProcessed failed', [
                        'company_id' => $command->companyId,
                        'marketplace' => $command->marketplace,
                        'stage' => $command->stage,
                        'source' => $dataSource->getSourceId(),
                        'document_id' => $documentId,
                        'preliminary' => $command->preliminary,
                        'exception_class' => $e::class,
                        'exception_message' => $e->getMessage(),
                    ]);

                    throw $e;
                }
            }

            // Контрольная сумма строк PLDocument vs marketplace_costs (только для COSTS)
            if (CloseStage::COSTS === $stage && null !== $controlSumBefore) {
                $plDocumentSum = array_reduce(
                    $allPlEntries,
                    static function (string $carry, PLEntryDTO $entry): string {
                        // Сторно (is_negative=false для затрат) уменьшает сумму
                        if (!$entry->isNegative) {
                            return bcsub($carry, $entry->amount, 2);
                        }

                        return bcadd($carry, $entry->amount, 2);
                    },
                    '0',
                );

                $delta = abs((float) $controlSumBefore - (float) $plDocumentSum);

                if ($delta > 0.01) {
                    // Контрольная сумма не сошлась — бросаем исключение, внешний
                    // wrapInTransaction откатит создание PLDocument и UPDATE
                    // marketplace_costs.document_id (ручной deletePLDocument
                    // больше не нужен — раньше он оставлял висящий document_id,
                    // т.к. DELETE коммитился отдельно от UPDATE).
                    throw new \RuntimeException(sprintf('[MonthClose] Контрольная сумма не сошлась: marketplace_costs=%s, PLDocument=%s, delta=%s. Документ удалён, закрытие отменено.', $controlSumBefore, $plDocumentSum, $delta));
                }

                $this->logger->info('[MonthClose] Control sum verified', [
                    'control_sum_costs' => $controlSumBefore,
                    'control_sum_document' => $plDocumentSum,
                    'delta' => $delta,
                ]);
            }

            // Только финальное закрытие: оперативный документ пересобирается следующим прогоном (cron 04:45),
            // а откат из-за строки, пришедшей в миллисекундном окне, шумел бы ошибкой в ночной пересборке.
            if (!$command->preliminary) {
                $this->assertSourcesFullyLinked($command, $stage, $marketplace, $periodFrom, $periodTo, $documentId);
                $this->assertReportDaysStillReady($command, $marketplace, $periodFrom, $periodTo);
            }

            $plDocumentIds[] = $documentId;

            $this->logger->info('[MonthClose] PLDocument created', [
                'document_id' => $documentId,
                'entries' => count($allPlEntries),
                'sources' => array_map(static fn ($s) => $s->getSourceId(), $sourcesUsed),
            ]);
        }

        // 4. Закрыть этап
        $monthClose->closeStage(
            $stage,
            $command->actorUserId,
            $plDocumentIds,
            $preflightResult->toArray(),
        );

        // 5. Маркировка предзакрытия в settings (per-stage).
        // Флаги/таймстемпы хранятся раздельно по этапам:
        //   settings.last_close_was_preliminary[stage] = bool
        //   settings.preliminary_calculated_at[stage]  = ISO 8601 | null
        // Это критично: финальное закрытие одного этапа НЕ должно ослаблять
        // защиту соседнего этапа от автоматической пересборки.
        $settings = $monthClose->getSettings() ?? [];

        $flagsByStage = $settings['last_close_was_preliminary'] ?? [];
        if (!is_array($flagsByStage)) {
            $flagsByStage = [];
        }
        $flagsByStage[$command->stage] = $command->preliminary;
        $settings['last_close_was_preliminary'] = $flagsByStage;

        $datesByStage = $settings['preliminary_calculated_at'] ?? [];
        if (!is_array($datesByStage)) {
            $datesByStage = [];
        }
        $datesByStage[$command->stage] = $command->preliminary
            ? $closedAt->format(\DateTimeInterface::ATOM)
            : null;
        $settings['preliminary_calculated_at'] = $datesByStage;

        $monthClose->setSettings($settings);

        $this->monthCloseRepository->save($monthClose);

        $this->logger->info('[MonthClose] Stage closed', [
            'month_close_id' => $monthClose->getId(),
            'stage' => $command->stage,
            'pl_documents' => count($plDocumentIds),
        ]);

        return [
            'monthCloseId' => $monthClose->getId(),
            'plDocumentIds' => $plDocumentIds,
            'preflightResult' => $preflightResult,
        ];
    }

    /**
     * Инвариант после привязки (M-01): ни один источник этапа не находит строк, которые
     * обязаны войти в документ, но остались без него. Нарушение — строка появилась между
     * привязкой и проверкой (параллельная обработка дня) либо привязка разошлась с агрегацией.
     * Бросает RuntimeException, как и контрольная сумма: транзакция откатывается целиком,
     * ретрай Messenger перечитает данные и закроет уже с новой строкой.
     */
    private function assertSourcesFullyLinked(
        CloseMonthStageCommand $command,
        CloseStage $stage,
        MarketplaceType $marketplace,
        string $periodFrom,
        string $periodTo,
        string $documentId,
    ): void {
        $remaining = $this->integrityChecker->findStillUnprocessed(
            $this->getSourcesForStage($stage, $marketplace),
            $command->companyId,
            $command->marketplace,
            $periodFrom,
            $periodTo,
            $command->preliminary,
        );

        if ([] === $remaining) {
            return;
        }

        $this->logger->error('[MonthClose] Rows left unlinked after document build', [
            'company_id' => $command->companyId,
            'marketplace' => $command->marketplace,
            'period' => sprintf('%s..%s', $periodFrom, $periodTo),
            'stage' => $command->stage,
            'document_id' => $documentId,
            'check' => 'unlinked_rows',
            'sources' => $remaining,
        ]);

        throw new \RuntimeException(sprintf('[MonthClose] После привязки к документу %s остались необработанные строки периода %s..%s: %s. Закрытие отменено.', $documentId, $periodFrom, $periodTo, implode(', ', array_map(static fn (array $row): string => sprintf('%s (%d)', $row['source'], $row['entries']), $remaining))));
    }

    /**
     * Повторная проверка дней перед коммитом финального закрытия: статус дня мог измениться
     * за время сборки документа. Остаточное окно между этой проверкой и коммитом — миллисекунды.
     */
    private function assertReportDaysStillReady(
        CloseMonthStageCommand $command,
        MarketplaceType $marketplace,
        string $periodFrom,
        string $periodTo,
    ): void {
        $coverage = $this->integrityChecker->checkReportDays($command->companyId, $marketplace, $periodFrom, $periodTo);

        if (null === $coverage || $coverage->isReady()) {
            return;
        }

        $this->logger->warning('[MonthClose] Close blocked: report days changed during close', [
            'company_id' => $command->companyId,
            'marketplace' => $command->marketplace,
            'period' => sprintf('%s..%s', $periodFrom, $periodTo),
            'stage' => $command->stage,
            'check' => 'report_days_ready',
            'violations' => count($coverage->violations),
        ]);

        throw new \DomainException(sprintf('Закрытие невозможно: отчёты за %d из %d ожидаемых дней периода изменились во время закрытия и не готовы: %s. Повторите закрытие после обработки.', count($coverage->violations), $coverage->expectedDays, implode(', ', array_map(static fn ($violation): string => $violation->label(), array_slice($coverage->violations, 0, 5)))));
    }

    /**
     * @return MarketplaceDataSourceInterface[]
     */
    private function getSourcesForStage(CloseStage $stage, MarketplaceType $marketplace): array
    {
        $result = [];
        foreach ($this->dataSources as $source) {
            if ($source->getStage() === $stage && $source->supports($marketplace)) {
                $result[] = $source;
            }
        }

        return $result;
    }

    private function resolveSource(MarketplaceType $marketplace): PLDocumentSource
    {
        return match ($marketplace) {
            MarketplaceType::WILDBERRIES => PLDocumentSource::MARKETPLACE_WB,
            MarketplaceType::OZON => PLDocumentSource::MARKETPLACE_OZON,
            MarketplaceType::YANDEX_MARKET => PLDocumentSource::MARKETPLACE_YANDEX,
            MarketplaceType::SBER_MEGAMARKET => PLDocumentSource::MARKETPLACE_SBER,
        };
    }

    private function resolveStream(CloseStage $stage): PLDocumentStream
    {
        return match ($stage) {
            CloseStage::SALES_RETURNS => PLDocumentStream::REVENUE,
            CloseStage::COSTS => PLDocumentStream::COSTS,
        };
    }
}

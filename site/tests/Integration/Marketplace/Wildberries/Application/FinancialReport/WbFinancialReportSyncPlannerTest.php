<?php

declare(strict_types=1);

namespace App\Tests\Integration\Marketplace\Wildberries\Application\FinancialReport;

use App\Company\Entity\Company;
use App\Marketplace\Entity\MarketplaceFinancialReportSyncStatus;
use App\Marketplace\Enum\FinancialReportSyncMode;
use App\Marketplace\Enum\FinancialReportSyncStatus;
use App\Marketplace\Enum\MarketplaceType;
use App\Marketplace\Exception\MarketplaceRateLimitException;
use App\Marketplace\Message\ProcessDayReportMessage;
use App\Marketplace\Message\SyncWbFinancialReportDayMessage;
use App\Marketplace\Repository\MarketplaceFinancialReportSyncStatusRepository;
use App\Marketplace\Wildberries\Application\FinancialReport\WbFinancialReportPeriodResolver;
use App\Marketplace\Wildberries\Application\FinancialReport\WbFinancialReportSyncPlanner;
use App\Marketplace\Wildberries\Application\FinancialReport\WbFinancialReportSyncStatusUpdater;
use App\Marketplace\Wildberries\Infrastructure\Query\ActiveWbConnectionsQuery;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Marketplace\MarketplaceRawDocumentBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class WbFinancialReportSyncPlannerTest extends IntegrationTestCase
{
    private const REPORT_TYPE = 'sales_report';

    private ActiveWbConnectionsQuery $connectionsQuery;
    private MarketplaceFinancialReportSyncStatusRepository $statusRepository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connectionsQuery = self::getContainer()->get(ActiveWbConnectionsQuery::class);
        $this->statusRepository = self::getContainer()->get(MarketplaceFinancialReportSyncStatusRepository::class);
    }

    public function testActiveWbConnectionsQueryReturnsLegacyAndNewConnectionKeys(): void
    {
        [$companyId, $connectionId] = $this->seedActiveConnection();

        $rows = $this->connectionsQuery->execute($companyId, $connectionId);

        self::assertCount(1, $rows);
        self::assertSame($connectionId, $rows[0]['id']);
        self::assertSame($connectionId, $rows[0]['connection_id']);
        self::assertSame($companyId, $rows[0]['company_id']);
    }

    public function testSyncableConnectionsExcludeConnectionWhoseApiKeyIsRejected(): void
    {
        [$brokenCompanyId, $brokenConnectionId] = $this->seedActiveConnection();
        [$workingCompanyId, $workingConnectionId] = $this->seedActiveConnection(
            '44444444-4444-4444-4444-444444444444',
            '55555555-5555-4555-8555-555555555555',
        );
        $this->markAuthFailed($brokenConnectionId);

        $syncable = array_column($this->connectionsQuery->executeSyncable(), 'connection_id');
        $all = array_column($this->connectionsQuery->execute(), 'connection_id');

        self::assertContains($workingConnectionId, $syncable);
        self::assertNotContains($brokenConnectionId, $syncable);
        self::assertSame([], $this->connectionsQuery->executeSyncable($brokenCompanyId, $brokenConnectionId));
        self::assertCount(1, $this->connectionsQuery->executeSyncable($workingCompanyId, $workingConnectionId));
        self::assertContains($brokenConnectionId, $all, 'Диагностика по-прежнему видит подключение со сломанным ключом.');
    }

    public function testPlannerDoesNotDispatchDaysForConnectionWhoseApiKeyIsRejected(): void
    {
        [$companyId, $connectionId] = $this->seedActiveConnection();
        $this->markAuthFailed($connectionId);
        $bus = new InMemoryMessageBus();
        $planner = $this->planner($bus, new \DateTimeImmutable('2026-05-21 10:00:00 Europe/Moscow'));

        self::assertSame(0, $planner->planDaily($companyId, $connectionId, false));
        self::assertSame(0, $planner->planRefreshRecentDays($companyId, $connectionId, 14, 1));
        self::assertSame([], $bus->messages);
    }

    public function testPlanDailyWithoutForceSkipsSuccessAndDispatchesMissing(): void
    {
        [$companyId, $connectionId] = $this->seedActiveConnection();
        $day = new \DateTimeImmutable('2026-05-20 00:00:00 Europe/Moscow');
        $this->persistStatus($companyId, $connectionId, $day, FinancialReportSyncStatus::SUCCESS);

        $bus = new InMemoryMessageBus();
        $planner = $this->planner($bus, new \DateTimeImmutable('2026-05-21 00:00:00 Europe/Moscow'));

        self::assertSame(0, $planner->planDaily($companyId, $connectionId, false));

        [$otherCompanyId, $otherConnectionId] = $this->seedActiveConnection(
            '44444444-4444-4444-4444-444444444444',
            '55555555-5555-4555-8555-555555555555',
        );

        self::assertSame(1, $planner->planDaily($otherCompanyId, $otherConnectionId, false));
    }

    public function testPlanDailySchedulesYesterdayDate(): void
    {
        [$companyId, $connectionId] = $this->seedActiveConnection();
        $bus = new InMemoryMessageBus();
        $planner = $this->planner($bus, new \DateTimeImmutable('2026-05-21 10:00:00 Europe/Moscow'));

        $count = $planner->planDaily($companyId, $connectionId, false);

        self::assertSame(1, $count);
        self::assertCount(1, $bus->messages);
        self::assertSame('2026-05-20', $bus->messages[0]->businessDate);
        self::assertSame('daily', $bus->messages[0]->mode);
    }

    public function testPlanDailyWithoutForceSkipsFinalAndInFlightStatuses(): void
    {
        [$companyIdA, $connectionIdA] = $this->seedActiveConnection('aaaa1111-1111-1111-1111-111111111111', 'aaaa2222-2222-4222-8222-222222222222');
        [$companyIdB, $connectionIdB] = $this->seedActiveConnection('bbbb1111-1111-1111-1111-111111111111', 'bbbb2222-2222-4222-8222-222222222222');
        [$companyIdC, $connectionIdC] = $this->seedActiveConnection('cccc1111-1111-1111-1111-111111111111', 'cccc2222-2222-4222-8222-222222222222');
        [$companyIdD, $connectionIdD] = $this->seedActiveConnection('dddd1111-1111-1111-1111-111111111111', 'dddd2222-2222-4222-8222-222222222222');

        $day = new \DateTimeImmutable('2026-05-20 00:00:00 Europe/Moscow');
        $this->persistStatus($companyIdA, $connectionIdA, $day, FinancialReportSyncStatus::SUCCESS);
        $this->persistStatus($companyIdB, $connectionIdB, $day, FinancialReportSyncStatus::EMPTY);
        $this->persistStatus($companyIdC, $connectionIdC, $day, FinancialReportSyncStatus::LOADING);
        $this->persistStatus($companyIdD, $connectionIdD, $day, FinancialReportSyncStatus::PROCESSING);

        $bus = new InMemoryMessageBus();
        $planner = $this->planner($bus, new \DateTimeImmutable('2026-05-21 10:00:00 Europe/Moscow'));

        $count = $planner->planDaily(force: false);

        self::assertSame(0, $count);
        self::assertCount(0, $bus->messages);
    }

    public function testPlanDailyWithForceDispatchesSuccessEmptyButNotInFlight(): void
    {
        [$companyIdA, $connectionIdA] = $this->seedActiveConnection('11111111-1111-1111-1111-111111111111', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
        [$companyIdB, $connectionIdB] = $this->seedActiveConnection('22222222-2222-2222-2222-222222222222', 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb');
        [$companyIdC, $connectionIdC] = $this->seedActiveConnection('33333333-3333-3333-3333-333333333333', 'cccccccc-cccc-4ccc-8ccc-cccccccccccc');

        $day = new \DateTimeImmutable('2026-05-20 00:00:00 Europe/Moscow');
        $this->persistStatus($companyIdA, $connectionIdA, $day, FinancialReportSyncStatus::SUCCESS);
        $this->persistStatus($companyIdB, $connectionIdB, $day, FinancialReportSyncStatus::EMPTY);
        $this->persistStatus($companyIdC, $connectionIdC, $day, FinancialReportSyncStatus::LOADING);

        $bus = new InMemoryMessageBus();
        $planner = $this->planner($bus, new \DateTimeImmutable('2026-05-21 00:00:00 Europe/Moscow'));

        $count = $planner->planDaily(force: true);

        self::assertSame(2, $count);
        self::assertCount(2, $bus->messages);
        self::assertTrue($bus->messages[0]->forceRefresh);
        self::assertTrue($bus->messages[1]->forceRefresh);
    }

    public function testPlanRefresh14DaysSkipsInFlightAndUsesForceRefresh(): void
    {
        [$companyId, $connectionId] = $this->seedActiveConnection();
        $dayInFlight = new \DateTimeImmutable('2026-05-19');
        $this->persistStatus($companyId, $connectionId, $dayInFlight, FinancialReportSyncStatus::LOADING);

        $bus = new InMemoryMessageBus();
        $planner = $this->planner($bus, new \DateTimeImmutable('2026-05-21 12:00:00 Europe/Moscow'));

        $count = $planner->planRefresh14Days($companyId, $connectionId);
        self::assertSame(0, $count);

        foreach ($bus->messages as $message) {
            self::assertTrue($message->forceRefresh);
            self::assertNotSame('2026-05-19', $message->businessDate);
        }
    }

    public function testPlanRefresh14DaysDefaultDispatchesOnlyOneDayPerConnection(): void
    {
        [$companyId, $connectionId] = $this->seedActiveConnection();
        $this->persistStatus(
            $companyId,
            $connectionId,
            new \DateTimeImmutable('2026-05-16 00:00:00 Europe/Moscow'),
            FinancialReportSyncStatus::EMPTY,
        );

        $bus = new InMemoryMessageBus();
        $planner = $this->planner($bus, new \DateTimeImmutable('2026-05-21 12:00:00 Europe/Moscow'));

        $count = $planner->planRefresh14Days($companyId, $connectionId);

        self::assertSame(1, $count);
        self::assertCount(1, $bus->messages);
        self::assertSame('refresh_14d', $bus->messages[0]->mode);
        self::assertTrue($bus->messages[0]->forceRefresh);
    }

    public function testPlanRefresh14DaysWithExplicitMaxDaysFourteenDispatchesFourteenDays(): void
    {
        [$companyId, $connectionId] = $this->seedActiveConnection();
        $this->persistStatus(
            $companyId,
            $connectionId,
            new \DateTimeImmutable('2026-05-16 00:00:00 Europe/Moscow'),
            FinancialReportSyncStatus::EMPTY,
        );

        $bus = new InMemoryMessageBus();
        $planner = $this->planner($bus, new \DateTimeImmutable('2026-05-21 12:00:00 Europe/Moscow'));

        $count = $planner->planRefresh14Days($companyId, $connectionId, 14);

        self::assertSame(1, $count);
        self::assertCount(1, $bus->messages);
        self::assertContains('2026-05-16', array_map(static fn (SyncWbFinancialReportDayMessage $m): string => $m->businessDate, $bus->messages));
        self::assertSame(
            array_fill(0, 1, true),
            array_map(static fn (SyncWbFinancialReportDayMessage $m): bool => $m->forceRefresh, $bus->messages),
        );
    }

    public function testPlanMissingDispatchesRetryDueAndMissingWithMaxDaysLimit(): void
    {
        [$companyId, $connectionId] = $this->seedActiveConnection();

        $bus = new InMemoryMessageBus();
        $planner = $this->planner($bus, new \DateTimeImmutable('2026-01-05 12:00:00 Europe/Moscow'));

        $this->persistStatus($companyId, $connectionId, new \DateTimeImmutable('2026-01-01'), FinancialReportSyncStatus::SUCCESS);
        $this->persistStatus($companyId, $connectionId, new \DateTimeImmutable('2026-01-02'), FinancialReportSyncStatus::FAILED, null, 429, MarketplaceRateLimitException::class);
        $this->persistStatus($companyId, $connectionId, new \DateTimeImmutable('2026-01-03'), FinancialReportSyncStatus::FAILED, new \DateTimeImmutable('2026-01-06 12:00:00 Europe/Moscow'), 429, MarketplaceRateLimitException::class);
        // 2026-01-04 status missing

        $count = $planner->planMissing($companyId, $connectionId, 2);

        self::assertSame(1, $count);
        self::assertCount(1, $bus->messages);
        self::assertSame(['2026-01-04'], array_map(static fn (SyncWbFinancialReportDayMessage $m): string => $m->businessDate, $bus->messages));
        self::assertSame(['missing'], array_map(static fn (SyncWbFinancialReportDayMessage $m): string => $m->mode, $bus->messages));
        self::assertSame([false], array_map(static fn (SyncWbFinancialReportDayMessage $m): bool => $m->forceRefresh, $bus->messages));
    }

    public function testPlanMissingSkipsSuccessAndEmptyStatuses(): void
    {
        [$companyId, $connectionId] = $this->seedActiveConnection();
        $bus = new InMemoryMessageBus();
        $planner = $this->planner($bus, new \DateTimeImmutable('2026-01-05 12:00:00 Europe/Moscow'));

        $this->persistStatus($companyId, $connectionId, new \DateTimeImmutable('2026-01-01'), FinancialReportSyncStatus::SUCCESS);
        $this->persistStatus($companyId, $connectionId, new \DateTimeImmutable('2026-01-02'), FinancialReportSyncStatus::EMPTY);

        $count = $planner->planMissing($companyId, $connectionId, 10);

        self::assertSame(2, $count);
        self::assertSame(['2026-01-03', '2026-01-04'], array_map(static fn (SyncWbFinancialReportDayMessage $m): string => $m->businessDate, $bus->messages));
    }

    public function testPlanMissingDispatchesOnlyFqcnRateLimitFailures(): void
    {
        [$companyId, $connectionId] = $this->seedActiveConnection();

        $bus = new InMemoryMessageBus();
        $planner = $this->planner($bus, new \DateTimeImmutable('2026-01-05 12:00:00 Europe/Moscow'));

        $this->persistStatus($companyId, $connectionId, new \DateTimeImmutable('2026-01-01'), FinancialReportSyncStatus::FAILED, null, 429, MarketplaceRateLimitException::class);
        $this->persistStatus($companyId, $connectionId, new \DateTimeImmutable('2026-01-02'), FinancialReportSyncStatus::FAILED, null, 429, 'MarketplaceRateLimitException');
        $this->persistStatus($companyId, $connectionId, new \DateTimeImmutable('2026-01-03'), FinancialReportSyncStatus::FAILED, null, 500, 'TestException');
        $this->persistStatus($companyId, $connectionId, new \DateTimeImmutable('2026-01-04'), FinancialReportSyncStatus::FAILED, null, 400, 'BadRequestException');

        $count = $planner->planMissing($companyId, $connectionId, 1);

        self::assertSame(0, $count);
        self::assertSame([], array_map(static fn (SyncWbFinancialReportDayMessage $m): string => $m->businessDate, $bus->messages));
    }

    public function testPlanInitialCreatesTasksFromStartDateToYesterday(): void
    {
        [$companyId, $connectionId] = $this->seedActiveConnection();
        $bus = new InMemoryMessageBus();
        $planner = $this->planner($bus, new \DateTimeImmutable('2026-01-05 12:00:00 Europe/Moscow'));

        $count = $planner->planInitial($companyId, $connectionId, new \DateTimeImmutable('2026-01-02 00:00:00 Europe/Moscow'), 3);

        self::assertSame(3, $count);
        self::assertSame(['2026-01-02', '2026-01-03', '2026-01-04'], array_map(static fn (SyncWbFinancialReportDayMessage $m): string => $m->businessDate, $bus->messages));
        self::assertSame(['initial', 'initial', 'initial'], array_map(static fn (SyncWbFinancialReportDayMessage $m): string => $m->mode, $bus->messages));
    }

    public function testPlanDueRetryRecoversStaleProcessingDayOnceAndNeverTouchesFreshOrSuccessDays(): void
    {
        [$companyId, $connectionId] = $this->seedActiveConnection();
        $now = new \DateTimeImmutable();
        $stale = new \DateTimeImmutable('2026-05-18 00:00:00 Europe/Moscow');
        $fresh = new \DateTimeImmutable('2026-05-19 00:00:00 Europe/Moscow');
        $success = new \DateTimeImmutable('2026-05-20 00:00:00 Europe/Moscow');
        $this->persistLoadedProcessingStatus($companyId, $connectionId, $stale);
        $this->persistLoadedProcessingStatus($companyId, $connectionId, $fresh);
        $this->persistStatus($companyId, $connectionId, $success, FinancialReportSyncStatus::SUCCESS);
        $this->backdate($companyId, $stale, '-7 hours');
        $this->backdate($companyId, $success, '-72 hours');
        $this->em->clear();

        $bus = new InMemoryMessageBus();
        $planner = $this->planner($bus, $now);
        $from = new \DateTimeImmutable('2026-05-01 00:00:00 Europe/Moscow');
        $to = new \DateTimeImmutable('2026-05-31 00:00:00 Europe/Moscow');

        // R-01: до фикса такой день не возвращался ни одним планировщиком и висел навсегда.
        self::assertSame(1, $planner->planDueRetry($companyId, $connectionId, 10, $from, $to));
        self::assertSame([], $bus->messages, 'Повторная загрузка из API не запускается.');
        self::assertSame(1, $bus->processMessagesCount());
        self::assertSame('2026-05-18', $bus->processMessages[0]->businessDate);
        self::assertSame('daily', $bus->processMessages[0]->mode);

        $this->em->clear();
        $recovered = $this->statusRepository->findByBusinessDay($companyId, MarketplaceType::WILDBERRIES, self::REPORT_TYPE, $stale);
        self::assertInstanceOf(MarketplaceFinancialReportSyncStatus::class, $recovered);
        self::assertSame(FinancialReportSyncStatus::PROCESSING, $recovered->getStatus());
        self::assertSame($bus->processMessages[0]->rawDocumentId, $recovered->getRawDocumentId(), 'raw-документ не потерян и не пересоздан.');

        // Второй проход (следующий cron) не должен повторно отправить тот же день.
        self::assertSame(0, $planner->planDueRetry($companyId, $connectionId, 10, $from, $to));
        self::assertSame(1, $bus->processMessagesCount());
    }

    public function testReclaimedDayIsFinalizedToSuccessWithTheContextOfTheRedispatchedMessage(): void
    {
        [$companyId, $connectionId] = $this->seedActiveConnection();
        $day = new \DateTimeImmutable('2026-05-18 00:00:00 Europe/Moscow');
        $this->persistLoadedProcessingStatus($companyId, $connectionId, $day);
        $this->backdate($companyId, $day, '-7 hours');
        $this->em->clear();

        $status = $this->statusRepository->findByBusinessDay($companyId, MarketplaceType::WILDBERRIES, self::REPORT_TYPE, $day);
        self::assertInstanceOf(MarketplaceFinancialReportSyncStatus::class, $status);
        $rawDocumentId = $status->getRawDocumentId();
        self::assertNotNull($rawDocumentId);

        $company = $this->em->find(Company::class, $companyId);
        self::assertInstanceOf(Company::class, $company);
        $rawDocument = MarketplaceRawDocumentBuilder::aDocument()
            ->withId($rawDocumentId)
            ->forCompany($company)
            ->withMarketplace(MarketplaceType::WILDBERRIES)
            ->withPeriod($day, $day)
            ->build();
        $this->em->persist($rawDocument);
        $this->em->flush();

        $bus = new InMemoryMessageBus();
        $this->planner($bus, new \DateTimeImmutable())->planDueRetry($companyId, $connectionId, 1, new \DateTimeImmutable('2026-05-01 00:00:00 Europe/Moscow'), new \DateTimeImmutable('2026-05-31 00:00:00 Europe/Moscow'));
        self::assertSame(1, $bus->processMessagesCount());
        $message = $bus->processMessages[0];

        // Pipeline дошёл до конца: ровно тот контекст, который шаги получают из ProcessDayReportMessage.
        $rawDocument->markCompleted();
        $this->em->flush();
        self::getContainer()->get(WbFinancialReportSyncStatusUpdater::class)->syncByRawPipelineResult($rawDocument, null, [
            'sync_status_id' => $message->syncStatusId,
            'company_id' => $message->companyId,
            'connection_id' => $message->connectionId,
            'marketplace' => $message->marketplace,
            'report_type' => $message->reportType,
            'mode' => $message->mode,
            'business_date' => $message->businessDate,
            'raw_document_id' => $message->rawDocumentId,
        ]);
        $this->em->flush();
        $this->em->clear();

        $finalized = $this->statusRepository->findByBusinessDay($companyId, MarketplaceType::WILDBERRIES, self::REPORT_TYPE, $day);
        self::assertInstanceOf(MarketplaceFinancialReportSyncStatus::class, $finalized);
        self::assertSame(FinancialReportSyncStatus::SUCCESS, $finalized->getStatus(), 'Иначе день перехватывался бы каждые 6 часов.');
    }

    private function planner(InMemoryMessageBus $bus, \DateTimeImmutable $clockNow): WbFinancialReportSyncPlanner
    {
        $clock = new MockClock($clockNow);
        $resolver = new WbFinancialReportPeriodResolver($clock);

        return new WbFinancialReportSyncPlanner(
            $this->connectionsQuery,
            $resolver,
            $this->statusRepository,
            $bus,
            $clock,
        );
    }

    private function persistStatus(
        string $companyId,
        string $connectionId,
        \DateTimeImmutable $day,
        FinancialReportSyncStatus $status,
        ?\DateTimeImmutable $nextRetryAt = null,
        int $errorStatusCode = 500,
        string $errorClass = 'TestException',
    ): void {
        $entity = new MarketplaceFinancialReportSyncStatus(
            Uuid::uuid7()->toString(),
            $companyId,
            $connectionId,
            MarketplaceType::WILDBERRIES,
            self::REPORT_TYPE,
            'endpoint',
            $day,
        );

        $entity->markLoading(FinancialReportSyncMode::DAILY);

        match ($status) {
            FinancialReportSyncStatus::SUCCESS => $entity->markSuccess(),
            FinancialReportSyncStatus::EMPTY => $entity->markEmpty(),
            FinancialReportSyncStatus::LOADING => null,
            FinancialReportSyncStatus::PROCESSING => $entity->markProcessing(),
            FinancialReportSyncStatus::FAILED => $entity->markFailedRetryable($errorClass, 'failed', $errorStatusCode, null, $nextRetryAt),
            default => null,
        };

        $this->statusRepository->save($entity);
        $this->em->flush();
    }

    private function persistLoadedProcessingStatus(string $companyId, string $connectionId, \DateTimeImmutable $day): void
    {
        $entity = new MarketplaceFinancialReportSyncStatus(
            Uuid::uuid7()->toString(),
            $companyId,
            $connectionId,
            MarketplaceType::WILDBERRIES,
            self::REPORT_TYPE,
            'endpoint',
            $day,
        );
        $entity->markLoading(FinancialReportSyncMode::DAILY);
        $entity->markRawLoaded(Uuid::uuid4()->toString(), 10, 'hash');
        $entity->markProcessing();

        $this->statusRepository->save($entity);
        $this->em->flush();
    }

    private function backdate(string $companyId, \DateTimeImmutable $day, string $modify): void
    {
        $this->em->getConnection()->executeStatement(
            'UPDATE marketplace_financial_report_sync_statuses SET updated_at = :ts WHERE company_id = :companyId AND business_date = :day',
            [
                'ts' => (new \DateTimeImmutable($modify))->format('Y-m-d H:i:s'),
                'companyId' => $companyId,
                'day' => $day->format('Y-m-d'),
            ],
        );
    }

    /** @return array{0:string,1:string} */
    private function seedActiveConnection(?string $companyId = null, ?string $connectionId = null): array
    {
        $cid = $companyId ?? '11111111-1111-1111-1111-111111111111';
        $connection = $connectionId ?? '22222222-2222-4222-8222-222222222222';

        $existing = $this->em->find(Company::class, $cid);
        if (!$existing instanceof Company) {
            $ownerId = Uuid::uuid7()->toString();
            $owner = UserBuilder::aUser()
                ->withId($ownerId)
                ->withEmail(sprintf('owner+%s@example.test', $ownerId))
                ->build();
            $company = CompanyBuilder::aCompany()->withId($cid)->withOwner($owner)->build();
            $this->em->persist($owner);
            $this->em->persist($company);
            $this->em->flush();
        }

        $this->seedConnectionForExistingCompany($cid, $connection);

        return [$cid, $connection];
    }

    private function markAuthFailed(string $connectionId): void
    {
        $this->em->getConnection()->update(
            'marketplace_connections',
            ['auth_status' => 'failed', 'auth_failure_count' => 3],
            ['id' => $connectionId],
        );
    }

    private function seedConnectionForExistingCompany(string $companyId, string $connectionId): void
    {
        $this->em->getConnection()->insert('marketplace_connections', [
            'id' => $connectionId,
            'company_id' => $companyId,
            'marketplace' => 'wildberries',
            'connection_type' => 'seller',
            'api_key' => 'encrypted-key',
            'is_active' => true,
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            'updated_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
    }
}

final class InMemoryMessageBus implements MessageBusInterface
{
    /** @var list<SyncWbFinancialReportDayMessage> */
    public array $messages = [];

    /** @var list<ProcessDayReportMessage> */
    public array $processMessages = [];

    public function processMessagesCount(): int
    {
        return \count($this->processMessages);
    }

    public function dispatch(object $message, array $stamps = []): Envelope
    {
        if ($message instanceof SyncWbFinancialReportDayMessage) {
            $this->messages[] = $message;
        }

        if ($message instanceof ProcessDayReportMessage) {
            $this->processMessages[] = $message;
        }

        return new Envelope($message, $stamps);
    }
}

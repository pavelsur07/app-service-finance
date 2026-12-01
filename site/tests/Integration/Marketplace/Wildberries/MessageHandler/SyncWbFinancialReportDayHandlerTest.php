<?php

declare(strict_types=1);

namespace App\Tests\Integration\Marketplace\Wildberries\MessageHandler;

use App\Company\Entity\Company;
use App\Marketplace\Entity\MarketplaceConnection;
use App\Marketplace\Entity\MarketplaceFinancialReportSyncError;
use App\Marketplace\Entity\MarketplaceFinancialReportSyncStatus;
use App\Marketplace\Entity\MarketplaceRawDocument;
use App\Marketplace\Enum\FinancialReportSyncMode;
use App\Marketplace\Enum\FinancialReportSyncStatus;
use App\Marketplace\Enum\MarketplaceConnectionType;
use App\Marketplace\Enum\MarketplaceType;
use App\Marketplace\Enum\PipelineStatus;
use App\Marketplace\Message\ProcessDayReportMessage;
use App\Marketplace\Message\SyncWbFinancialReportDayMessage;
use App\Marketplace\Wildberries\Application\Service\WbFinanceCooldownStorageInterface;
use App\Marketplace\Wildberries\Application\Service\WbFinanceRateLimiter;
use App\Marketplace\Wildberries\Infrastructure\Api\WbFinanceSalesReportClient;
use App\Marketplace\Wildberries\MessageHandler\SyncWbFinancialReportDayHandler;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class SyncWbFinancialReportDayHandlerTest extends IntegrationTestCase
{
    public function testServiceWiring(): void
    {
        self::assertInstanceOf(SyncWbFinancialReportDayHandler::class, self::getContainer()->get(SyncWbFinancialReportDayHandler::class));
    }

    public function testEmptyResponseMarksEmptyWithoutRawDocumentAndWithoutDispatch(): void
    {
        $bus = $this->swapBusSpy();
        $company = $this->createCompany(9201);
        $connection = $this->createWbSellerConnection($company, 9201);
        $this->swapWbClient([new MockResponse('', ['http_code' => 204])]);

        $handler = self::getContainer()->get(SyncWbFinancialReportDayHandler::class);
        $handler($this->message($company->getId(), $connection->getId(), false));

        $status = $this->findStatus($connection->getId(), $company->getId(), '2026-05-19');
        self::assertNotNull($status);
        self::assertSame(FinancialReportSyncStatus::EMPTY, $status->getStatus());
        self::assertSame(0, $this->countRawDocuments($company->getId(), '2026-05-19'));
        self::assertCount(0, $this->filterProcessMessages($bus->messages));
    }

    public function testRowsResponseCreatesRawDocumentMarksProcessingAndDispatches(): void
    {
        $bus = $this->swapBusSpy();
        $company = $this->createCompany(9202);
        $connection = $this->createWbSellerConnection($company, 9202);
        $this->swapWbClient([
            new MockResponse('[{"rrdId":11},{"rrdId":12}]', ['http_code' => 200]),
            new MockResponse('[]', ['http_code' => 200]),
        ]);

        $this->handleUntilReportEnd($bus, $this->message($company->getId(), $connection->getId(), false), $company->getId());

        $status = $this->findStatus($connection->getId(), $company->getId(), '2026-05-19');
        self::assertNotNull($status);
        self::assertSame(FinancialReportSyncStatus::PROCESSING, $status->getStatus());

        $raw = $this->findRawDocument($company->getId(), '2026-05-19');
        self::assertNotNull($raw);
        self::assertSame(2, $raw->getRecordsCount());

        $messages = $this->filterProcessMessages($bus->messages);
        self::assertCount(1, $messages);
        self::assertSame($raw->getId(), $messages[0]->rawDocumentId);
    }

    /**
     * Регрессия: страница короче limit — не конец отчёта. Документация WB велит
     * запрашивать дальше с rrdId последней строки до 204 или []; раньше handler
     * завершал день на первой неполной странице и терял хвост.
     */
    public function testShortPageIsNotLastAndTailIsLoadedUntilEmptyPage(): void
    {
        $bus = $this->swapBusSpy();
        $company = $this->createCompany(9220);
        $companyId = (string) $company->getId();
        $connection = $this->createWbSellerConnection($company, 9220);
        $pages = ['[{"rrdId":11},{"rrdId":12}]', '[{"rrdId":13}]', '[]'];
        $this->swapWbClient(static function () use (&$pages): MockResponse {
            return new MockResponse((string) array_shift($pages), ['http_code' => 200]);
        });

        $sent = $this->handleUntilReportEnd($bus, $this->message($companyId, $connection->getId(), false), $companyId);

        self::assertSame([], $pages, 'все три страницы запрошены, конец — пустой ответ');
        $raw = $this->findRawDocument($companyId, '2026-05-19');
        self::assertNotNull($raw);
        self::assertSame([['rrdId' => 11], ['rrdId' => 12], ['rrdId' => 13]], $raw->getRawData());
        self::assertSame(3, $raw->getRecordsCount());

        $status = $this->findStatus($connection->getId(), $companyId, '2026-05-19');
        self::assertNotNull($status);
        self::assertSame(FinancialReportSyncStatus::PROCESSING, $status->getStatus());

        $messages = $this->filterProcessMessages($sent);
        self::assertCount(1, $messages, 'день уходит в обработку один раз — после пустой страницы');
        self::assertSame($raw->getId(), $messages[0]->rawDocumentId);
    }

    public function testUnexpectedExceptionIsStillRethrownOrHandledByExistingPolicy(): void
    {
        $company = $this->createCompany(9203);
        $connection = $this->createWbSellerConnection($company, 9203);
        $this->swapWbClient([new MockResponse('{"error":"temporary"}', ['http_code' => 500])]);

        $handler = self::getContainer()->get(SyncWbFinancialReportDayHandler::class);
        $this->expectException(\Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException::class);

        try {
            $handler($this->message($company->getId(), $connection->getId(), false));
        } finally {
            $status = $this->findStatus($connection->getId(), $company->getId(), '2026-05-19');
            self::assertNotNull($status);
            self::assertSame(FinancialReportSyncStatus::FAILED, $status->getStatus());

            $error = $this->findLastError($status->getId());
            self::assertNotNull($error);
            self::assertSame('App\Marketplace\Exception\MarketplaceTemporaryApiException', $error->getErrorClass());
        }
    }

    public function testTrulyUnexpectedExceptionMarksFailedRetryableAndRethrows(): void
    {
        $company = $this->createCompany(9305);
        $connection = $this->createWbSellerConnection($company, 9305);
        $http = new MockHttpClient(static function (): MockResponse {
            throw new \RuntimeException('boom: unexpected infrastructure error');
        });
        self::getContainer()->set(WbFinanceSalesReportClient::class, new WbFinanceSalesReportClient($http, $this->createRateLimiter()));

        $handler = self::getContainer()->get(SyncWbFinancialReportDayHandler::class);
        $this->expectException(\RuntimeException::class);

        try {
            $handler($this->message($company->getId(), $connection->getId(), false));
        } finally {
            $status = $this->findStatus($connection->getId(), $company->getId(), '2026-05-19');
            self::assertNotNull($status);
            self::assertSame(FinancialReportSyncStatus::FAILED, $status->getStatus());
            self::assertNotNull($status->getNextRetryAt(), 'Статус должен остаться видимым для retry-планировщика.');
            self::assertSame(\RuntimeException::class, $status->getLastErrorClass());
            self::assertSame('boom: unexpected infrastructure error', $status->getLastErrorMessage());
        }
    }

    public function testRemote429SetsSharedCooldownAndNextDaySkipsHttp(): void
    {
        $bus = $this->swapBusSpy();
        $company = $this->createCompany(9291);
        $connection = $this->createWbSellerConnection($company, 9291);
        $connection->setSettings(['seller_id' => 'seller-9291']);
        $this->em->flush();
        $storage = new InMemoryWbFinanceCooldownStorage();
        $requestCount = 0;
        $http = new MockHttpClient(static function () use (&$requestCount): MockResponse {
            ++$requestCount;

            return new MockResponse('{"error":"rate"}', ['http_code' => 429, 'response_headers' => ['x-ratelimit-retry: 120']]);
        });
        self::getContainer()->set(WbFinanceSalesReportClient::class, new WbFinanceSalesReportClient($http, $this->createRateLimiter($storage)));

        $handler = self::getContainer()->get(SyncWbFinancialReportDayHandler::class);
        $handler($this->message($company->getId(), $connection->getId(), false));
        $handler(new SyncWbFinancialReportDayMessage($company->getId(), $connection->getId(), '2026-05-20', FinancialReportSyncMode::DAILY->value, false));

        self::assertSame(1, $requestCount);
        self::assertNotNull($storage->getUntilTimestamp('wb_finance:sales_reports:cooldown:connection:'.$connection->getId()));
        self::assertNull($storage->getUntilTimestamp('wb_finance:sales_reports:cooldown:seller-9291'));

        $firstStatus = $this->findStatus($connection->getId(), $company->getId(), '2026-05-19');
        $secondStatus = $this->findStatus($connection->getId(), $company->getId(), '2026-05-20');
        self::assertNotNull($firstStatus);
        self::assertNotNull($secondStatus);
        self::assertSame(FinancialReportSyncStatus::QUEUED, $firstStatus->getStatus());
        self::assertSame(FinancialReportSyncStatus::QUEUED, $secondStatus->getStatus());
        self::assertCount(2, $this->filterSyncMessages($bus->messages));
    }

    public function testConnectionFallbackBucketsAllowTwoUnknownSellerConnectionsToCallApiBackToBack(): void
    {
        $this->swapBusSpy();
        $companyA = $this->createCompany(9292);
        $companyB = $this->createCompany(9293);
        $connectionA = $this->createWbSellerConnection($companyA, 9292);
        $connectionB = $this->createWbSellerConnection($companyB, 9293);
        $requestCount = 0;
        $http = new MockHttpClient(static function () use (&$requestCount): MockResponse {
            ++$requestCount;

            return new MockResponse('', ['http_code' => 204]);
        });
        self::getContainer()->set(WbFinanceSalesReportClient::class, new WbFinanceSalesReportClient($http, $this->createRateLimiter(new InMemoryWbFinanceCooldownStorage())));

        $handler = self::getContainer()->get(SyncWbFinancialReportDayHandler::class);
        $handler($this->message($companyA->getId(), $connectionA->getId(), false));
        $handler($this->message($companyB->getId(), $connectionB->getId(), false));

        self::assertSame(2, $requestCount);
        $secondStatus = $this->findStatus($connectionB->getId(), $companyB->getId(), '2026-05-19');
        self::assertNotNull($secondStatus);
        self::assertSame(FinancialReportSyncStatus::EMPTY, $secondStatus->getStatus());
    }

    public function testCooldownExpiresAndAllowsApiRequestAgain(): void
    {
        $storage = new InMemoryWbFinanceCooldownStorage();
        $clock = new MockClock('2026-05-19T00:00:00Z');
        $limiter = $this->createRateLimiter($storage, $clock);

        $limiter->setSalesReportsCooldownUntil('seller-after-cooldown', new \DateTimeImmutable('2026-05-19T00:01:00Z'));
        self::assertNotNull($limiter->getActiveSalesReportsCooldownUntil('seller-after-cooldown'));

        $clock->modify('+61 seconds');

        self::assertNull($limiter->getActiveSalesReportsCooldownUntil('seller-after-cooldown'));
        self::assertNull($limiter->tryConsume($limiter->buildSalesReportsRateLimitKeyForSellerBucket('seller-after-cooldown')));
    }

    public function testConflictMarksConflictAndThrowsUnrecoverable(): void
    {
        $company = $this->createCompany(9204);
        $connection = $this->createWbSellerConnection($company, 9204);
        $businessDate = new \DateTimeImmutable('2026-05-19');

        $existingRaw = $this->createRaw($company, $businessDate, [['rrdId' => 1]], 1, PipelineStatus::RUNNING);
        $this->swapWbClient([new MockResponse('[{"rrdId":2}]', ['http_code' => 200])]);

        $handler = self::getContainer()->get(SyncWbFinancialReportDayHandler::class);
        $this->expectException(UnrecoverableMessageHandlingException::class);

        try {
            $handler($this->message($company->getId(), $connection->getId(), true));
        } finally {
            $status = $this->findStatus($connection->getId(), $company->getId(), '2026-05-19');
            self::assertNotNull($status);
            self::assertSame(FinancialReportSyncStatus::CONFLICT, $status->getStatus());

            $error = $this->findLastError($status->getId());
            self::assertNotNull($error);
            self::assertSame('App\Marketplace\Wildberries\Exception\WbRawDocumentRefreshConflictException', $error->getErrorClass());
            self::assertSame($existingRaw->getId(), $this->findRawDocument($company->getId(), '2026-05-19')?->getId());
        }
    }

    public function testForceRefreshIsPropagatedToProcessDayReportMessage(): void
    {
        $bus = $this->swapBusSpy();
        $company = $this->createCompany(9205);
        $connection = $this->createWbSellerConnection($company, 9205);
        $this->swapWbClient([
            new MockResponse('[{"rrdId":2}]', ['http_code' => 200]),
            new MockResponse('[]', ['http_code' => 200]),
        ]);

        $this->handleUntilReportEnd($bus, $this->message($company->getId(), $connection->getId(), true), $company->getId());

        $messages = $this->filterProcessMessages($bus->messages);
        self::assertCount(1, $messages);
        self::assertTrue($messages[0]->forceRefresh);
    }

    public function testExistingCompletedRawWithForceFalseUsesCanonicalRawDocument(): void
    {
        $bus = $this->swapBusSpy();
        $company = $this->createCompany(9206);
        $connection = $this->createWbSellerConnection($company, 9206);
        $existing = $this->createRaw($company, new \DateTimeImmutable('2026-05-19'), [['rrdId' => 100]], 1, PipelineStatus::COMPLETED);
        $this->swapWbClient([
            new MockResponse('[{"rrdId":200}]', ['http_code' => 200]),
            new MockResponse('[]', ['http_code' => 200]),
        ]);

        $this->handleUntilReportEnd($bus, $this->message($company->getId(), $connection->getId(), false), $company->getId());

        $raw = $this->findRawDocument($company->getId(), '2026-05-19');
        self::assertNotNull($raw);
        self::assertSame($existing->getId(), $raw->getId());
        self::assertSame([['rrdId' => 200]], $raw->getRawData());
        self::assertCount(1, $this->filterProcessMessages($bus->messages));
    }

    public function testExistingCompletedRawWithForceTrueRefreshesRawData(): void
    {
        $company = $this->createCompany(9207);
        $connection = $this->createWbSellerConnection($company, 9207);
        $existing = $this->createRaw($company, new \DateTimeImmutable('2026-05-19'), [['rrdId' => 300]], 1, PipelineStatus::COMPLETED);
        $this->swapWbClient([new MockResponse('[{"rrdId":301},{"rrdId":302}]', ['http_code' => 200])]);

        $handler = self::getContainer()->get(SyncWbFinancialReportDayHandler::class);
        $handler($this->message($company->getId(), $connection->getId(), true));

        $raw = $this->findRawDocument($company->getId(), '2026-05-19');
        self::assertNotNull($raw);
        self::assertSame($existing->getId(), $raw->getId());
        self::assertSame([['rrdId' => 301], ['rrdId' => 302]], $raw->getRawData());
        self::assertSame(2, $raw->getRecordsCount());
    }

    public function testRateLimitExceptionIsStoredAsRetryableFailureAndNotRethrown(): void
    {
        $company = $this->createCompany(9208);
        $connection = $this->createWbSellerConnection($company, 9208);
        $this->swapWbClient([new MockResponse('{"error":"too many"}', ['http_code' => 429, 'response_headers' => ['x-ratelimit-retry: 120']])]);

        $handler = self::getContainer()->get(SyncWbFinancialReportDayHandler::class);
        $handler($this->message($company->getId(), $connection->getId(), false));

        $status = $this->findStatus($connection->getId(), $company->getId(), '2026-05-19');
        self::assertNotNull($status);
        self::assertSame(FinancialReportSyncStatus::QUEUED, $status->getStatus());
        self::assertNotNull($status->getNextRetryAt());

        $error = $this->findLastError($status->getId());
        self::assertNotNull($error);
        self::assertSame('App\Marketplace\Exception\MarketplaceRateLimitException', $error->getErrorClass());
        self::assertSame(429, $error->getStatusCode());
        self::assertSame(0, $status->getRecordsCount());
    }

    public function testAuthExceptionMarksAuthFailedAndStoresError(): void
    {
        /** @var object{messages: list<object>} $bus */
        $bus = $this->swapBusSpy();
        $company = $this->createCompany(9209);
        $connection = $this->createWbSellerConnection($company, 9209);
        $this->swapWbClient([new MockResponse('{"error":"auth"}', ['http_code' => 401])]);

        $handler = self::getContainer()->get(SyncWbFinancialReportDayHandler::class);

        // Без исключения: иначе Messenger добавляет к error хендлера ещё CRITICAL
        // «Removing from transport», захват сбоя воркера и запись в очередь failed.
        $handler($this->message($company->getId(), $connection->getId(), false));

        $status = $this->findStatus($connection->getId(), $company->getId(), '2026-05-19');
        self::assertNotNull($status);
        self::assertSame(FinancialReportSyncStatus::AUTH_FAILED, $status->getStatus());
        $error = $this->findLastError($status->getId());
        self::assertNotNull($error);
        self::assertSame('App\Marketplace\Exception\MarketplaceAuthException', $error->getErrorClass());
        self::assertSame([], $bus->messages, 'Ни обработки дня, ни продолжения после отказа ключа.');
    }

    public function testInvalidBusinessDateThrowsAndSkipsStatusCreation(): void
    {
        $company = $this->createCompany(9210);
        $connection = $this->createWbSellerConnection($company, 9210);
        $handler = self::getContainer()->get(SyncWbFinancialReportDayHandler::class);
        $this->expectException(\DomainException::class);

        try {
            $handler(new SyncWbFinancialReportDayMessage($company->getId(), $connection->getId(), '2026-02-31', FinancialReportSyncMode::MANUAL->value, false));
        } finally {
            self::assertNull($this->findStatus($connection->getId(), $company->getId(), '2026-02-28'));
        }
    }

    public function testInactiveConnectionSkips(): void
    {
        $company = $this->createCompany(9211);
        $connection = $this->createWbSellerConnection($company, 9211);
        $connection->setIsActive(false);
        $this->em->flush();

        $handler = self::getContainer()->get(SyncWbFinancialReportDayHandler::class);
        $handler($this->message($company->getId(), $connection->getId(), false));
        self::assertNull($this->findStatus($connection->getId(), $company->getId(), '2026-05-19'));
    }

    public function testConnectionWhoseApiKeyIsRejectedSkipsWithoutCallingWbApi(): void
    {
        $company = $this->createCompany(9213);
        $connection = $this->createWbSellerConnection($company, 9213);
        $this->em->getConnection()->update(
            'marketplace_connections',
            ['auth_status' => 'failed', 'auth_failure_count' => 3],
            ['id' => $connection->getId()],
        );
        $this->em->refresh($connection);
        $companyId = $company->getId();
        self::assertNotNull($companyId);

        $handler = self::getContainer()->get(SyncWbFinancialReportDayHandler::class);
        $handler($this->message($companyId, $connection->getId(), false));

        self::assertNull($this->findStatus($connection->getId(), $companyId, '2026-05-19'));
    }

    public function testWrongMarketplaceOrConnectionTypeSkips(): void
    {
        $company = $this->createCompany(9212);

        $ozon = new MarketplaceConnection('aaaaaaaa-aaaa-4aaa-8aaa-000000009212', $company, MarketplaceType::OZON, MarketplaceConnectionType::SELLER);
        $ozon->setApiKey('oz')->setIsActive(true);
        $this->em->persist($ozon);

        $wbPerformance = new MarketplaceConnection('aaaaaaaa-aaaa-4aaa-8aaa-000000009213', $company, MarketplaceType::WILDBERRIES, MarketplaceConnectionType::PERFORMANCE);
        $wbPerformance->setApiKey('wb')->setIsActive(true);
        $this->em->persist($wbPerformance);
        $this->em->flush();

        $handler = self::getContainer()->get(SyncWbFinancialReportDayHandler::class);
        $handler($this->message($company->getId(), $ozon->getId(), false));
        $handler($this->message($company->getId(), $wbPerformance->getId(), false));

        self::assertNull($this->findStatus($ozon->getId(), $company->getId(), '2026-05-19'));
        self::assertNull($this->findStatus($wbPerformance->getId(), $company->getId(), '2026-05-19'));
    }

    public function testLocalRateLimitPostponesWithoutCallingWbApi(): void
    {
        $company = $this->createCompany(9214);
        $connection = $this->createWbSellerConnection($company, 9214);
        $requestCount = 0;
        $client = new WbFinanceSalesReportClient(
            new MockHttpClient(static function () use (&$requestCount): MockResponse {
                ++$requestCount;

                return new MockResponse('[]', ['http_code' => 200]);
            }),
            $this->createRateLimiter(),
        );
        $bucketId = $client->resolveSalesReportsBucketId($connection);
        self::assertNull($client->tryConsume($client->buildSalesReportsRateLimitKeyForSellerBucket($bucketId)));
        self::getContainer()->set(WbFinanceSalesReportClient::class, $client);

        $handler = self::getContainer()->get(SyncWbFinancialReportDayHandler::class);
        $handler($this->message($company->getId(), $connection->getId(), false));

        self::assertSame(0, $requestCount);
        $status = $this->findStatus($connection->getId(), $company->getId(), '2026-05-19');
        self::assertNotNull($status);
        self::assertSame(FinancialReportSyncStatus::QUEUED, $status->getStatus());
        self::assertNotNull($status->getNextRetryAt());
    }

    public function testStaleContinuationIsSkippedWithoutCallingWbApi(): void
    {
        $company = $this->createCompany(9215);
        $connection = $this->createWbSellerConnection($company, 9215);
        $stagingRawDocumentId = 'bbbbbbbb-bbbb-4bbb-8bbb-000000009215';
        $status = new MarketplaceFinancialReportSyncStatus(
            'cccccccc-cccc-4ccc-8ccc-000000009215',
            $company->getId(),
            $connection->getId(),
            MarketplaceType::WILDBERRIES,
            'sales_report',
            'wildberries::finance-sales-reports-detailed',
            new \DateTimeImmutable('2026-05-19'),
        );
        $status->markQueued(FinancialReportSyncMode::MANUAL, false);
        $status->scheduleNextRetryAt(new \DateTimeImmutable('2026-05-19T12:00:00Z'), $stagingRawDocumentId, 20);
        $this->em->persist($status);
        $this->em->flush();

        $requestCount = 0;
        self::getContainer()->set(WbFinanceSalesReportClient::class, new WbFinanceSalesReportClient(
            new MockHttpClient(static function () use (&$requestCount): MockResponse {
                ++$requestCount;

                return new MockResponse('[]', ['http_code' => 200]);
            }),
            $this->createRateLimiter(),
        ));

        $handler = self::getContainer()->get(SyncWbFinancialReportDayHandler::class);
        $handler(new SyncWbFinancialReportDayMessage($company->getId(), $connection->getId(), '2026-05-19', FinancialReportSyncMode::MANUAL->value, false, 10, $stagingRawDocumentId));

        self::assertSame(0, $requestCount);
    }

    public function testDuplicateContinuationAfterFinalPageIsSkippedWithoutCallingWbApi(): void
    {
        $bus = $this->swapBusSpy();
        $company = $this->createCompany(9216);
        $connection = $this->createWbSellerConnection($company, 9216);
        $firstPageRows = $this->pageRows(1, WbFinanceSalesReportClient::PAGE_SIZE);
        $this->swapWbClient([new MockResponse(json_encode($firstPageRows, \JSON_THROW_ON_ERROR), ['http_code' => 200])]);

        $handler = self::getContainer()->get(SyncWbFinancialReportDayHandler::class);
        $handler($this->message($company->getId(), $connection->getId(), false));
        $continuation = $this->filterSyncMessages($bus->messages)[0] ?? null;
        self::assertInstanceOf(SyncWbFinancialReportDayMessage::class, $continuation);

        $this->makeStatusRetryDue($company->getId(), '2026-05-19');
        $this->swapWbClient([new MockResponse('[{"rrdId":100001}]', ['http_code' => 200])]);
        $handler($continuation);

        $requestCount = 0;
        $this->swapWbClient(static function () use (&$requestCount): MockResponse {
            ++$requestCount;

            return new MockResponse('[]', ['http_code' => 200]);
        });
        $handler($continuation);

        self::assertSame(0, $requestCount);
    }

    public function testTerminalFailureAfterPartialPageMarksStagingRawDocumentFailed(): void
    {
        $bus = $this->swapBusSpy();
        $company = $this->createCompany(9217);
        $connection = $this->createWbSellerConnection($company, 9217);
        $firstPageRows = $this->pageRows(1, WbFinanceSalesReportClient::PAGE_SIZE);
        $this->swapWbClient([new MockResponse(json_encode($firstPageRows, \JSON_THROW_ON_ERROR), ['http_code' => 200])]);

        $handler = self::getContainer()->get(SyncWbFinancialReportDayHandler::class);
        $handler($this->message($company->getId(), $connection->getId(), false));
        $continuation = $this->filterSyncMessages($bus->messages)[0] ?? null;
        self::assertInstanceOf(SyncWbFinancialReportDayMessage::class, $continuation);
        $rawDocumentId = $continuation->rawDocumentId;
        self::assertNotNull($rawDocumentId);

        $this->makeStatusRetryDue($company->getId(), '2026-05-19');
        $this->swapWbClient([new MockResponse('{"error":"bad request"}', ['http_code' => 400])]);
        $this->expectException(UnrecoverableMessageHandlingException::class);

        try {
            $handler($continuation);
        } finally {
            $raw = $this->em->find(MarketplaceRawDocument::class, $rawDocumentId);
            self::assertInstanceOf(MarketplaceRawDocument::class, $raw);
            self::assertSame(PipelineStatus::FAILED, $raw->getProcessingStatus());

            $status = $this->findStatus($connection->getId(), $company->getId(), '2026-05-19');
            self::assertNotNull($status);
            self::assertSame(FinancialReportSyncStatus::FAILED_FINAL, $status->getStatus());
            self::assertNull($status->getStagingRawDocumentId());
            self::assertNull($status->getNextRrdId());
        }
    }

    /**
     * Прод, 16.09.2026: день загружен, перепроверка получила 400 от WB. Ссылка на прежний
     * документ терялась в markLoading(), и день выпадал из отчёта при целых данных.
     */
    public function testRejectedRefreshKeepsLinkToPreviouslyLoadedDocument(): void
    {
        $this->swapBusSpy();
        $company = $this->createCompany(9220);
        $connection = $this->createWbSellerConnection($company, 9220);
        $existing = $this->createRaw($company, new \DateTimeImmutable('2026-05-19'), [['rrdId' => 700]], 1, PipelineStatus::COMPLETED);
        $this->createLoadedStatus($company, $connection, $existing);
        $this->swapWbClient([new MockResponse('{"error":"bad request"}', ['http_code' => 400])]);
        $this->expectException(UnrecoverableMessageHandlingException::class);

        $handler = self::getContainer()->get(SyncWbFinancialReportDayHandler::class);
        try {
            $handler($this->message((string) $company->getId(), $connection->getId(), false));
        } finally {
            $this->em->clear();
            $status = $this->findStatus($connection->getId(), (string) $company->getId(), '2026-05-19');
            self::assertNotNull($status);
            self::assertSame(FinancialReportSyncStatus::FAILED_FINAL, $status->getStatus());
            self::assertSame($existing->getId(), $status->getRawDocumentId());

            $raw = $this->em->find(MarketplaceRawDocument::class, $existing->getId());
            self::assertInstanceOf(MarketplaceRawDocument::class, $raw);
            self::assertSame(PipelineStatus::COMPLETED, $raw->getProcessingStatus());
            self::assertSame([['rrdId' => 700]], $raw->getRawData());
        }
    }

    public function testMultiPageRefreshDropsLinkWhileRewritingTheSameDocument(): void
    {
        /** @var object{messages: list<object>} $bus */
        $bus = $this->swapBusSpy();
        $company = $this->createCompany(9221);
        $connection = $this->createWbSellerConnection($company, 9221);
        $existing = $this->createRaw($company, new \DateTimeImmutable('2026-05-19'), [['rrdId' => 800]], 1, PipelineStatus::COMPLETED);
        $this->createLoadedStatus($company, $connection, $existing);
        $firstPageRows = $this->pageRows(1, WbFinanceSalesReportClient::PAGE_SIZE);
        $this->swapWbClient([new MockResponse(json_encode($firstPageRows, \JSON_THROW_ON_ERROR), ['http_code' => 200])]);

        $handler = self::getContainer()->get(SyncWbFinancialReportDayHandler::class);
        $handler($this->message((string) $company->getId(), $connection->getId(), false));

        $continuation = $this->filterSyncMessages($bus->messages)[0] ?? null;
        self::assertInstanceOf(SyncWbFinancialReportDayMessage::class, $continuation);
        self::assertSame($existing->getId(), $continuation->rawDocumentId);
        $status = $this->findStatus($connection->getId(), (string) $company->getId(), '2026-05-19');
        self::assertNotNull($status);
        self::assertSame($existing->getId(), $status->getStagingRawDocumentId());
        self::assertNull($status->getRawDocumentId(), 'Документ неполон, пока идёт перезапись страницами.');

        $this->makeStatusRetryDue((string) $company->getId(), '2026-05-19');
        $this->swapWbClient([new MockResponse('{"error":"bad request"}', ['http_code' => 400])]);
        $this->expectException(UnrecoverableMessageHandlingException::class);

        try {
            $handler($continuation);
        } finally {
            $this->em->clear();
            $status = $this->findStatus($connection->getId(), (string) $company->getId(), '2026-05-19');
            self::assertNotNull($status);
            self::assertSame(FinancialReportSyncStatus::FAILED_FINAL, $status->getStatus());
            self::assertNull($status->getRawDocumentId());
        }
    }

    public function testEmptyRefreshDropsLinkToPreviouslyLoadedDocument(): void
    {
        $this->swapBusSpy();
        $company = $this->createCompany(9222);
        $connection = $this->createWbSellerConnection($company, 9222);
        $existing = $this->createRaw($company, new \DateTimeImmutable('2026-05-19'), [['rrdId' => 900]], 1, PipelineStatus::COMPLETED);
        $this->createLoadedStatus($company, $connection, $existing);
        $this->swapWbClient([new MockResponse('', ['http_code' => 204])]);

        $handler = self::getContainer()->get(SyncWbFinancialReportDayHandler::class);
        $handler($this->message((string) $company->getId(), $connection->getId(), false));

        $status = $this->findStatus($connection->getId(), (string) $company->getId(), '2026-05-19');
        self::assertNotNull($status);
        self::assertSame(FinancialReportSyncStatus::EMPTY, $status->getStatus());
        self::assertNull($status->getRawDocumentId());
    }

    public function testHandlerRespectsPersistedFutureNextRetryAtWithoutCallingWbApi(): void
    {
        $bus = $this->swapBusSpy();
        $company = $this->createCompany(9218);
        $connection = $this->createWbSellerConnection($company, 9218);
        $status = new MarketplaceFinancialReportSyncStatus(
            'cccccccc-cccc-4ccc-8ccc-000000009218',
            $company->getId(),
            $connection->getId(),
            MarketplaceType::WILDBERRIES,
            'sales_report',
            'wildberries::finance-sales-reports-detailed',
            new \DateTimeImmutable('2026-05-19'),
        );
        $status->markQueued(FinancialReportSyncMode::MANUAL, false);
        $status->scheduleNextRetryAt(new \DateTimeImmutable('2099-01-01T00:00:00Z'), null, 0);
        $this->em->persist($status);
        $this->em->flush();

        $requestCount = 0;
        self::getContainer()->set(WbFinanceSalesReportClient::class, new WbFinanceSalesReportClient(
            new MockHttpClient(static function () use (&$requestCount): MockResponse {
                ++$requestCount;

                return new MockResponse('[]', ['http_code' => 200]);
            }),
            $this->createRateLimiter(),
        ));

        $handler = self::getContainer()->get(SyncWbFinancialReportDayHandler::class);
        $handler($this->message($company->getId(), $connection->getId(), false));

        self::assertSame(0, $requestCount);
        self::assertCount(1, $this->filterSyncMessages($bus->messages));
    }

    /**
     * Прогоняет день как воркер: первый вызов и все continuation до пустой страницы.
     * Continuation в проде приходят после задержки — next_retry_at сдвигается в прошлое.
     */
    /** @return list<object> все сообщения, отправленные за прогон */
    private function handleUntilReportEnd(object $bus, SyncWbFinancialReportDayMessage $message, ?string $companyId): array
    {
        $handler = self::getContainer()->get(SyncWbFinancialReportDayHandler::class);
        $handler($message);

        for ($handled = 0; $handled < 10; ++$handled) {
            /** @var list<object> $messages */
            $messages = get_object_vars($bus)['messages'];
            $continuations = $this->filterSyncMessages($messages);
            if (\count($continuations) <= $handled) {
                return $messages;
            }

            $this->makeStatusRetryDue((string) $companyId, $message->businessDate);
            $handler($continuations[$handled]);
        }

        self::fail('Отчёт не дошёл до пустой страницы за 10 continuation.');
    }

    private function message(string $companyId, string $connectionId, bool $forceRefresh): SyncWbFinancialReportDayMessage
    {
        return new SyncWbFinancialReportDayMessage($companyId, $connectionId, '2026-05-19', FinancialReportSyncMode::MANUAL->value, $forceRefresh);
    }

    private function createCompany(int $index): Company
    {
        $user = UserBuilder::aUser()->withIndex($index)->build();
        $company = CompanyBuilder::aCompany()->withIndex($index)->withOwner($user)->build();
        $this->em->persist($user);
        $this->em->persist($company);
        $this->em->flush();

        return $company;
    }

    private function createWbSellerConnection(Company $company, int $suffix): MarketplaceConnection
    {
        $connection = new MarketplaceConnection(sprintf('aaaaaaaa-aaaa-4aaa-8aaa-%012d', $suffix), $company, MarketplaceType::WILDBERRIES, MarketplaceConnectionType::SELLER);
        $connection->setApiKey('wb-test-token')->setIsActive(true);
        $this->em->persist($connection);
        $this->em->flush();

        return $connection;
    }

    private function createRaw(Company $company, \DateTimeImmutable $date, array $rows, int $count, PipelineStatus $status): MarketplaceRawDocument
    {
        $raw = new MarketplaceRawDocument(sprintf('bbbbbbbb-bbbb-4bbb-8bbb-%012d', random_int(1, 999999)), $company, MarketplaceType::WILDBERRIES, 'sales_report');
        $raw->setPeriodFrom($date);
        $raw->setPeriodTo($date);
        $raw->setApiEndpoint('wildberries::finance-sales-reports-detailed');
        $raw->setRawData($rows);
        $raw->setRecordsCount($count);
        $this->setRawDocumentProcessingStatus($raw, $status);
        $this->em->persist($raw);
        $this->em->flush();

        return $raw;
    }

    private function createLoadedStatus(Company $company, MarketplaceConnection $connection, MarketplaceRawDocument $raw): MarketplaceFinancialReportSyncStatus
    {
        $status = new MarketplaceFinancialReportSyncStatus(
            sprintf('cccccccc-cccc-4ccc-8ccc-%012d', random_int(1, 999999)),
            (string) $company->getId(),
            $connection->getId(),
            MarketplaceType::WILDBERRIES,
            'sales_report',
            'wildberries::finance-sales-reports-detailed',
            $raw->getPeriodFrom(),
        );
        $status->markLoading(FinancialReportSyncMode::DAILY);
        $status->markRawLoaded($raw->getId(), $raw->getRecordsCount(), 'rows-hash');
        $status->markSuccess();
        $this->em->persist($status);
        $this->em->flush();

        return $status;
    }

    /** @var list<MockResponse> */
    private array $wbMockResponses = [];

    private ?\Closure $wbMockResponseFactory = null;

    private bool $wbClientSwapped = false;

    /**
     * Подменяет WB-клиент один раз за тест; повторные вызовы лишь заменяют очередь
     * mock-ответов — TestContainer не позволяет заменить уже инициализированный сервис.
     *
     * @param list<MockResponse>|\Closure $responses
     */
    private function swapWbClient(array|\Closure $responses): void
    {
        if ($responses instanceof \Closure) {
            $this->wbMockResponseFactory = $responses;
            $this->wbMockResponses = [];
        } else {
            $this->wbMockResponseFactory = null;
            $this->wbMockResponses = $responses;
        }

        if ($this->wbClientSwapped) {
            return;
        }

        $http = new MockHttpClient(function (): MockResponse {
            if (null !== $this->wbMockResponseFactory) {
                return ($this->wbMockResponseFactory)();
            }

            $response = array_shift($this->wbMockResponses);
            if (!$response instanceof MockResponse) {
                throw new \LogicException('No queued WB mock response left.');
            }

            return $response;
        });

        // Щедрый лимит: до редизайна каждый swap создавал свежий limiter с полным
        // бюджетом; теперь клиент один на тест, и локальный троттлинг не должен
        // мешать сценариям с несколькими вызовами handler'а. Поведение троттлинга
        // проверяют отдельные тесты со своими клиентами.
        $limiter = new WbFinanceRateLimiter(
            new RateLimiterFactory(['id' => 'wb_finance', 'policy' => 'token_bucket', 'limit' => 1000, 'rate' => ['interval' => '61 seconds', 'amount' => 1000]], new InMemoryStorage()),
            new MockClock('2026-01-01T00:00:00Z'),
            null,
            null,
        );
        self::getContainer()->set(WbFinanceSalesReportClient::class, new WbFinanceSalesReportClient($http, $limiter));
        $this->wbClientSwapped = true;
    }

    /**
     * Continuation в проде приходит после задержки (financeRetryDelaySeconds = 70 с),
     * поэтому next_retry_at сдвигается в прошлое — иначе handler уйдёт в постпон-ветку
     * и не дойдёт до API-запроса.
     */
    private function makeStatusRetryDue(string $companyId, string $day): void
    {
        $this->em->getConnection()->executeStatement(
            'UPDATE marketplace_financial_report_sync_statuses SET next_retry_at = :ts WHERE company_id = :companyId AND business_date = :day',
            [
                'ts' => (new \DateTimeImmutable('-5 minutes'))->format('Y-m-d H:i:s'),
                'companyId' => $companyId,
                'day' => $day,
            ],
        );
        $this->em->clear();
    }

    private function swapBusSpy(): object
    {
        $spyBus = new class implements MessageBusInterface {
            /** @var list<object> */
            public array $messages = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->messages[] = $message;

                return new Envelope($message, $stamps);
            }
        };

        self::getContainer()->set(MessageBusInterface::class, $spyBus);

        return $spyBus;
    }

    /** @param list<object> $messages */
    private function filterProcessMessages(array $messages): array
    {
        return array_values(array_filter($messages, static fn (object $m): bool => $m instanceof ProcessDayReportMessage));
    }

    /** @param list<object> $messages */
    private function filterSyncMessages(array $messages): array
    {
        return array_values(array_filter($messages, static fn (object $m): bool => $m instanceof SyncWbFinancialReportDayMessage));
    }

    /** @return list<array{rrdId:int}> */
    private function pageRows(int $start, int $count): array
    {
        return array_map(static fn (int $rrdId): array => ['rrdId' => $rrdId], range($start, $start + $count - 1));
    }

    private function setRawDocumentProcessingStatus(MarketplaceRawDocument $document, PipelineStatus $status): void
    {
        $reflection = new \ReflectionProperty($document, 'processingStatus');
        $reflection->setAccessible(true);
        $reflection->setValue($document, $status);
    }

    private function findStatus(string $connectionId, string $companyId, string $date): ?MarketplaceFinancialReportSyncStatus
    {
        return $this->em->getRepository(MarketplaceFinancialReportSyncStatus::class)->findOneBy([
            'connectionId' => $connectionId,
            'companyId' => $companyId,
            'businessDate' => new \DateTimeImmutable($date),
            'reportType' => 'sales_report',
        ]);
    }

    private function findLastError(string $statusId): ?MarketplaceFinancialReportSyncError
    {
        return $this->em->getRepository(MarketplaceFinancialReportSyncError::class)->findOneBy([
            'syncStatusId' => $statusId,
        ], ['createdAt' => 'DESC']);
    }

    private function findRawDocument(string $companyId, string $date): ?MarketplaceRawDocument
    {
        return $this->em->getRepository(MarketplaceRawDocument::class)->findOneBy([
            'company' => $companyId,
            'marketplace' => MarketplaceType::WILDBERRIES,
            'documentType' => 'sales_report',
            'periodFrom' => new \DateTimeImmutable($date),
            'periodTo' => new \DateTimeImmutable($date),
        ]);
    }

    private function countRawDocuments(string $companyId, string $date): int
    {
        return $this->em->getRepository(MarketplaceRawDocument::class)->count([
            'company' => $companyId,
            'marketplace' => MarketplaceType::WILDBERRIES,
            'documentType' => 'sales_report',
            'periodFrom' => new \DateTimeImmutable($date),
            'periodTo' => new \DateTimeImmutable($date),
        ]);
    }

    private function createRateLimiter(?WbFinanceCooldownStorageInterface $storage = null, ?MockClock $clock = null): WbFinanceRateLimiter
    {
        return new WbFinanceRateLimiter(
            new RateLimiterFactory(['id' => 'wb_finance', 'policy' => 'token_bucket', 'limit' => 1, 'rate' => ['interval' => '61 seconds', 'amount' => 1]], new InMemoryStorage()),
            $clock ?? new MockClock('2026-01-01T00:00:00Z'),
            null,
            $storage,
        );
    }
}

final class InMemoryWbFinanceCooldownStorage implements WbFinanceCooldownStorageInterface
{
    /** @var array<string, int> */
    private array $values = [];

    public function getUntilTimestamp(string $key): ?int
    {
        return $this->values[$key] ?? null;
    }

    public function setUntilTimestamp(string $key, int $untilTimestamp, int $ttlSeconds): void
    {
        $this->values[$key] = $untilTimestamp;
    }
}

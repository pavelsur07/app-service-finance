<?php

declare(strict_types=1);

namespace App\Tests\Integration\MarketplaceEconomics;

use App\Marketplace\Enum\MarketplaceType;
use App\MarketplaceEconomics\Application\Action\DeleteSelfBuyoutAction;
use App\MarketplaceEconomics\Application\Action\RefreshEconomicsDayAction;
use App\MarketplaceEconomics\Application\Action\SaveSelfBuyoutsAction;
use App\MarketplaceEconomics\Application\DTO\SelfBuyoutInput;
use App\MarketplaceEconomics\Command\EconomicsHealthCheckCommand;
use App\MarketplaceEconomics\Command\RefreshEconomicsCommand;
use App\MarketplaceEconomics\Exception\InvalidSelfBuyoutException;
use App\MarketplaceEconomics\Exception\SelfBuyoutNotFoundException;
use App\MarketplaceEconomics\Facade\MarketplaceEconomicsFacadeInterface;
use App\MarketplaceEconomics\Infrastructure\Query\EconomicsStore;
use App\MarketplaceEconomics\Infrastructure\Query\SkuEconomicsQuery;
use App\MarketplaceOperations\Application\DTO\DayOperations;
use App\MarketplaceOperations\Application\DTO\DayWindow;
use App\MarketplaceOperations\Application\DTO\OperationInput;
use App\MarketplaceOperations\Enum\OperationKind;
use App\MarketplaceOperations\Facade\MarketplaceOperationsFacadeInterface;
use App\Shared\Domain\ValueObject\Money;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Marketplace\MarketplaceListingBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class SelfBuyoutsTest extends IntegrationTestCase
{
    private const DATE = '2026-11-10';

    private string $companyId;
    private string $listingId;
    private string $foreignListingId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->companyId = Uuid::uuid7()->toString();
        $this->listingId = Uuid::uuid7()->toString();
        $this->foreignListingId = Uuid::uuid7()->toString();
        $owner = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail('sb-'.$this->companyId.'@example.test')->build();
        $company = CompanyBuilder::aCompany()->withId($this->companyId)->withOwner($owner)->build();
        $foreignOwner = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail('sb-f-'.$this->companyId.'@example.test')->build();
        $foreign = CompanyBuilder::aCompany()->withId(Uuid::uuid7()->toString())->withOwner($foreignOwner)->build();
        $listing = MarketplaceListingBuilder::aListing()->withId($this->listingId)->forCompany($company)->withMarketplace(MarketplaceType::OZON)->withMarketplaceSku('701')->build();
        $foreignListing = MarketplaceListingBuilder::aListing()->withId($this->foreignListingId)->forCompany($foreign)->withMarketplace(MarketplaceType::OZON)->withMarketplaceSku('702')->build();
        foreach ([$owner, $company, $foreignOwner, $foreign, $listing, $foreignListing] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->connection->insert('marketplace_inventory_cost_prices', [
            'id' => Uuid::uuid7()->toString(), 'company_id' => $this->companyId, 'listing_id' => $this->listingId,
            'effective_from' => '2026-01-01', 'effective_to' => null, 'price_amount' => '300.00', 'price_currency' => 'RUB', 'created_at' => '2026-11-01 00:00:00',
        ]);
    }

    public function testDirectAdjustmentsExcludeStorageAndLimitFeeToSoldQuantity(): void
    {
        $this->canon(3, 9000);
        [$from, $to] = $this->period();
        $this->save(new SelfBuyoutInput($this->listingId, new \DateTimeImmutable(self::DATE), 4, 20000, false));
        $this->refresh();
        $facade = $this->facade();
        $a = $facade->directSelfBuyouts($this->companyId, $from, $to, 'ozon', ['2026-11' => 20])[$this->listingId][self::DATE];
        self::assertSame([3, 300000, 45000, 50000], [$a->quantity, $a->revenue, $a->commission, $a->vat]);
        self::assertSame([90000, 15000, 200000], [$a->loss, $a->fee, $a->expense]);
        self::assertSame([], $facade->directSelfBuyouts($this->companyId, $from, $to, 'wildberries', []));
        self::assertSame([], $facade->directSelfBuyouts(Uuid::uuid7()->toString(), $from, $to, null, []));
        $this->save(new SelfBuyoutInput($this->listingId, new \DateTimeImmutable(self::DATE), 1, 20000));
        self::assertSame([], $facade->directSelfBuyouts($this->companyId, $from, $to, null, []));
        $this->refresh();
        $a = $facade->directSelfBuyouts($this->companyId, $from, $to, 'ozon', [])[$this->listingId][self::DATE];
        self::assertSame([0, 20000, 35000], [$a->loss, $a->fee, $a->expense]);
    }

    public function testMarkMovesShareToSelfBuyoutsAndKeepsCanonAndCostPriceForPl(): void
    {
        $this->canon(3);
        $this->refresh();
        $costBefore = $this->facade()->costPrice($this->companyId, ...$this->period());
        $sumsBefore = $this->facade()->daySums($this->companyId, ...$this->period());

        $this->save(new SelfBuyoutInput($this->listingId, new \DateTimeImmutable(self::DATE), 1, 20000));
        self::assertSame(EconomicsStore::STALE, $this->connection->fetchOne('SELECT rules_version FROM me_day WHERE company_id = ?', [$this->companyId]));
        self::assertStringContainsString('1 days, 1 refreshed', $this->refresh());

        // 1 из 3 продаж: выручка 1000 и комиссия 150 уходят в «Самовыкупы» (СМ2 +850), вне канона — оплата за товар −1000
        self::assertSame(['external' => [-100000 - 20000, 1], 'md2' => [85000, 0]], $this->selfBuyoutLines());
        // себестоимость 1 шт. сторнирована строкой самовыкупа, контрольный итог для ОПиУ прежний
        self::assertSame(30000, (int) $this->connection->fetchOne("SELECT amount_minor FROM me_day_line WHERE company_id = ? AND level = 'cost_price' AND allocation_key = 'self_buyout'", [$this->companyId]));
        $costAfter = $this->facade()->costPrice($this->companyId, ...$this->period());
        self::assertSame([$costBefore->amountMinor, $costBefore->returnsMinor], [$costAfter->amountMinor, $costAfter->returnsMinor]);
        self::assertEquals($sumsBefore, $this->facade()->daySums($this->companyId, ...$this->period()));
        self::assertSame(Command::SUCCESS, $this->health());
    }

    public function testReportGetsOrganicSalesAndSelfBuyoutWithItsVatAlsoWithoutAllocation(): void
    {
        $this->canon(3);
        $this->save(new SelfBuyoutInput($this->listingId, new \DateTimeImmutable(self::DATE), 1));
        $this->refresh();

        foreach ([true, false] as $allocated) {
            $m = $this->container(SkuEconomicsQuery::class)->byListing($this->companyId, ...[...$this->period(), null, null, ['2026-11' => 20], $allocated])[$this->listingId];
            // НДС 20/120: органический с 2000 ₽ — 333,33; со всей выручки 3000 ₽ — 500,00; разница — самовыкупу
            self::assertSame([2, 200000, -33333, -30000], [$m->salesQty, $m->revenue, $m->vat, $m->commission], 'alloc '.(int) $allocated);
            self::assertSame([85000 - 100000 - 16667, 1], [$m->selfBuyout, $m->selfBuyoutQty], 'alloc '.(int) $allocated);
        }
    }

    public function testSelfBuyoutTakesUnitShareOfPoolOnlyInManagerialAllocatedView(): void
    {
        // хранение без SKU 900 ₽ — целиком на единственный SKU (по выручке: остатков нет)
        $this->canon(3, 90000);
        $this->refresh();
        $sumsBefore = $this->facade()->daySums($this->companyId, ...$this->period());
        $this->save(new SelfBuyoutInput($this->listingId, new \DateTimeImmutable(self::DATE), 1));
        $this->refresh();

        $report = fn (bool $allocated, bool $selfBuyouts) => $this->container(SkuEconomicsQuery::class)->byListing($this->companyId, ...[...$this->period(), null, null, [], $allocated, $selfBuyouts])[$this->listingId];
        // управленческий вид: треть хранения (1 из 3 штук) — в «Самовыкупах»; СМ3 SKU — как без переноса
        $managerial = $report(true, true);
        $marketplace = $report(true, false);
        self::assertSame([-60000, 85000 - 100000 - 30000], [$managerial->overhead, $managerial->selfBuyout]);
        self::assertSame([-90000, 0], [$marketplace->overhead, $marketplace->selfBuyout]);
        $full = static fn ($m): int => $m->revenue + $m->commission + $m->ads + $m->overhead;
        self::assertSame($full($marketplace) - 100000, $full($managerial), 'СМ3 меньше только на оплату за товар вне канона');
        // без разнесения нет ни пула, ни его переноса
        $unallocated = $report(false, true);
        self::assertSame([0, 85000 - 100000], [$unallocated->overhead, $unallocated->selfBuyout]);
        // затраты дня для гейта и R10 — прежние, гейт зелёный
        self::assertEquals($sumsBefore, $this->facade()->daySums($this->companyId, ...$this->period()));
        self::assertSame(Command::SUCCESS, $this->health());
    }

    public function testRepeatedSaveReplacesValueAndDeleteRestoresDay(): void
    {
        $this->canon(3);
        $this->refresh();
        $plain = $this->rows();

        $mark = new SelfBuyoutInput($this->listingId, new \DateTimeImmutable(self::DATE), 2, 0, false);
        $this->save($mark);
        $this->save($mark);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM me_self_buyout WHERE company_id = ?', [$this->companyId]));
        $this->refresh();
        $withMark = $this->rows();
        $this->save($mark);
        $this->refresh();
        self::assertSame($withMark, $this->rows(), 'повтор отметки — то же число строк');
        // товар не вернулся: себестоимость 2 × 300 — в «Самовыкупах»
        self::assertSame(['external' => [-200000 - 60000, 2], 'md2' => [170000, 0]], $this->selfBuyoutLines());

        $this->save(new SelfBuyoutInput($this->listingId, new \DateTimeImmutable(self::DATE), 1, 0, false));
        $this->refresh();
        self::assertSame(1, $this->selfBuyoutLines()['external'][1], 'значение заменено, а не прибавлено');

        $id = (string) $this->connection->fetchOne('SELECT id FROM me_self_buyout WHERE company_id = ?', [$this->companyId]);
        $this->container(DeleteSelfBuyoutAction::class)($this->companyId, $id);
        $this->refresh();
        self::assertSame($plain, $this->rows());
        self::assertSame([], $this->selfBuyoutLines());

        $this->expectException(SelfBuyoutNotFoundException::class);
        $this->container(DeleteSelfBuyoutAction::class)($this->companyId, $id);
    }

    public function testForeignListingFutureDateAndDuplicatesAreRejectedWholeBatch(): void
    {
        $date = new \DateTimeImmutable(self::DATE);
        foreach ([
            'чужой листинг' => [new SelfBuyoutInput($this->listingId, $date, 1), new SelfBuyoutInput($this->foreignListingId, $date, 1)],
            'дубль' => [new SelfBuyoutInput($this->listingId, $date, 1), new SelfBuyoutInput($this->listingId, $date, 2)],
            'будущее' => [new SelfBuyoutInput($this->listingId, new \DateTimeImmutable('+2 days'), 1)],
        ] as $case => $batch) {
            try {
                $this->save(...$batch);
                self::fail($case);
            } catch (InvalidSelfBuyoutException) {
            }
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM me_self_buyout'), $case);
        }
    }

    public function testSaveWaitsForDayHeldByRefresh(): void
    {
        // день витрины без пересчёта в этом тесте: блокировка пересчёта держалась бы до отката DAMA
        $this->connection->executeStatement(
            "INSERT INTO me_day (company_id, channel, connection_ref, operation_date, rules_version, canon_minor, unallocated_minor, cost_price_minor, without_cost_price, line_count, currency, refreshed_at)
             VALUES (?, 'ozon', 'cabinet-1', ?, ?, 0, 0, 0, 0, 0, 'RUB', now())",
            [$this->companyId, self::DATE, RefreshEconomicsDayAction::RULES_VERSION],
        );

        // другая сессия держит день витрины, как пересчёт между чтением отметок и записью дня
        $other = DriverManager::getConnection($this->connection->getParams());
        $other->beginTransaction();
        try {
            $other->executeStatement("SET LOCAL lock_timeout = '5s'");
            $other->executeStatement('SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))', ['key' => 'me:'.(new DayWindow($this->companyId, 'ozon', 'cabinet-1', self::DATE))->key()]);
            $this->connection->executeStatement("SET lock_timeout = '300ms'");
            try {
                $this->save(new SelfBuyoutInput($this->listingId, new \DateTimeImmutable(self::DATE), 1));
                self::fail('отметка записана мимо блокировки дня витрины');
            } catch (DriverException $e) {
                self::assertSame('55P03', $e->getSQLState(), 'ждёт блокировку дня витрины');
            }
        } finally {
            $other->rollBack();
            $other->close();
            $this->connection->executeStatement('SET lock_timeout = 0');
        }
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM me_self_buyout WHERE company_id = ?', [$this->companyId]));
        self::assertSame(RefreshEconomicsDayAction::RULES_VERSION, $this->connection->fetchOne('SELECT rules_version FROM me_day WHERE company_id = ?', [$this->companyId]));
    }

    public function testSaveWaitsForFirstRefreshOfDayNotYetInMart(): void
    {
        // дня в витрине ещё нет: пересчёт создаёт его впервые и держит дату отметок с чтения отметок до коммита
        $other = DriverManager::getConnection($this->connection->getParams());
        $other->beginTransaction();
        try {
            $other->executeStatement("SET LOCAL lock_timeout = '5s'");
            $other->executeStatement('SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))', ['key' => 'me-sb:'.$this->companyId.':'.self::DATE]);
            $this->connection->executeStatement("SET lock_timeout = '300ms'");
            try {
                $this->save(new SelfBuyoutInput($this->listingId, new \DateTimeImmutable(self::DATE), 1));
                self::fail('отметка записана, пока пересчёт впервые создаёт день, — пересчёт её не увидит');
            } catch (DriverException $e) {
                self::assertSame('55P03', $e->getSQLState(), 'ждёт блокировку даты отметок');
            }
        } finally {
            $other->rollBack();
            $other->close();
            $this->connection->executeStatement('SET lock_timeout = 0');
        }
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM me_self_buyout WHERE company_id = ?', [$this->companyId]));
    }

    public function testDeleteTakesDayLockBeforeDeletingMark(): void
    {
        $this->save(new SelfBuyoutInput($this->listingId, new \DateTimeImmutable(self::DATE), 1));
        $this->connection->executeStatement(
            "INSERT INTO me_day (company_id, channel, connection_ref, operation_date, rules_version, canon_minor, unallocated_minor, cost_price_minor, without_cost_price, line_count, currency, refreshed_at)
             VALUES (?, 'ozon', 'cabinet-1', ?, ?, 0, 0, 0, 0, 0, 'RUB', now())",
            [$this->companyId, self::DATE, RefreshEconomicsDayAction::RULES_VERSION],
        );
        $id = (string) $this->connection->fetchOne('SELECT id FROM me_self_buyout WHERE company_id = ?', [$this->companyId]);

        // удаление, как и сохранение, ждёт день витрины; порядок «день → строка отметки» — в коде Action
        $other = DriverManager::getConnection($this->connection->getParams());
        $other->beginTransaction();
        try {
            $other->executeStatement("SET LOCAL lock_timeout = '5s'");
            $other->executeStatement('SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))', ['key' => 'me:'.(new DayWindow($this->companyId, 'ozon', 'cabinet-1', self::DATE))->key()]);
            $this->connection->executeStatement("SET lock_timeout = '300ms'");
            try {
                $this->container(DeleteSelfBuyoutAction::class)($this->companyId, $id);
                self::fail('отметка удалена мимо блокировки дня витрины');
            } catch (DriverException $e) {
                self::assertSame('55P03', $e->getSQLState());
            }
        } finally {
            $other->rollBack();
            $other->close();
            $this->connection->executeStatement('SET lock_timeout = 0');
        }
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM me_self_buyout WHERE company_id = ?', [$this->companyId]));
    }

    public function testMarkBeforeSalesIsAppliedWhenDayAppears(): void
    {
        $this->save(new SelfBuyoutInput($this->listingId, new \DateTimeImmutable(self::DATE), 5));
        $this->canon(2);
        $this->refresh();

        // отмечено 5, продано 2 — учтено 2
        self::assertSame(2, $this->selfBuyoutLines()['external'][1]);
    }

    private function canon(int $sales, int $storageMinor = 0): void
    {
        $money = static fn (int $minor): Money => Money::fromMinor($minor, 'RUB');
        $ops = 0 === $storageMinor ? [] : [new OperationInput(OperationKind::STORAGE, 'ozon:field:storage', $money(-$storageMinor), ['st'], null)];
        for ($i = 0; $i < $sales; ++$i) {
            $ops[] = new OperationInput(OperationKind::SALE, 'ozon:field:sale_amount', $money(100000), ['p'.$i], $this->listingId, 1);
            $ops[] = new OperationInput(OperationKind::COMMISSION, 'ozon:field:sale_commission', $money(-15000), ['p'.$i], $this->listingId);
        }
        $facade = $this->container(MarketplaceOperationsFacadeInterface::class);
        $this->connection->transactional(fn () => $facade->replaceDay(new DayOperations($this->companyId, 'ozon', 'cabinet-1', new \DateTimeImmutable(self::DATE), 'test', $ops)));
    }

    private function save(SelfBuyoutInput ...$inputs): void
    {
        $this->container(SaveSelfBuyoutsAction::class)($this->companyId, array_values($inputs));
    }

    /** @return array<string, array{0: int, 1: int}> уровень => [сумма, штуки] строк `self_buyout` */
    private function selfBuyoutLines(): array
    {
        $lines = [];
        foreach ($this->connection->fetchAllAssociative(
            "SELECT level, SUM(amount_minor) AS amount, COALESCE(SUM(quantity), 0) AS qty FROM me_day_line
             WHERE company_id = ? AND measure = 'self_buyout' GROUP BY level ORDER BY level",
            [$this->companyId],
        ) as $row) {
            $lines[(string) $row['level']] = [(int) $row['amount'], (int) $row['qty']];
        }

        return $lines;
    }

    private function refresh(): string
    {
        $tester = new CommandTester($this->container(RefreshEconomicsCommand::class));
        $tester->execute([]);

        return $tester->getDisplay();
    }

    private function health(): int
    {
        return (new CommandTester(new EconomicsHealthCheckCommand(
            $this->container(EconomicsStore::class),
            new MockClock('2026-11-11 09:30:00'),
            $this->container(MarketplaceOperationsFacadeInterface::class),
            new NullLogger(),
        )))->execute([]);
    }

    private function rows(): int
    {
        return (int) $this->connection->fetchOne('SELECT count(*) FROM me_day_line WHERE company_id = ?', [$this->companyId]);
    }

    private function facade(): MarketplaceEconomicsFacadeInterface
    {
        return $this->container(MarketplaceEconomicsFacadeInterface::class);
    }

    /** @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable} */
    private function period(): array
    {
        return [new \DateTimeImmutable('2026-11-01'), new \DateTimeImmutable('2026-11-30')];
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function container(string $class): object
    {
        $service = self::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}

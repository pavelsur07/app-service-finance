<?php

declare(strict_types=1);

namespace App\Tests\Integration\MarketplaceEconomics;

use App\Company\Entity\Company;
use App\Marketplace\Entity\MarketplaceCost;
use App\Marketplace\Entity\MarketplaceCostCategory;
use App\Marketplace\Entity\MarketplaceListing;
use App\Marketplace\Enum\MarketplaceCostOperationType;
use App\Marketplace\Enum\MarketplaceType;
use App\MarketplaceAnalytics\Infrastructure\Query\UnitExtendedQuery;
use App\MarketplaceAnalytics\Infrastructure\Query\WidgetSummaryQuery;
use App\MarketplaceEconomics\Application\Action\DeleteSelfBuyoutAction;
use App\MarketplaceEconomics\Application\Action\RefreshEconomicsDayAction;
use App\MarketplaceEconomics\Application\Action\SaveSelfBuyoutsAction;
use App\MarketplaceEconomics\Application\DTO\SelfBuyoutInput;
use App\MarketplaceEconomics\Application\DTO\SkuEconomicsReport;
use App\MarketplaceEconomics\Application\DTO\WeeklyEconomicsSummary;
use App\MarketplaceEconomics\Command\EconomicsHealthCheckCommand;
use App\MarketplaceEconomics\Command\RefreshEconomicsCommand;
use App\MarketplaceEconomics\Domain\EconomicsLevel;
use App\MarketplaceEconomics\Domain\SelfBuyoutPurpose;
use App\MarketplaceEconomics\Domain\SkuMetrics;
use App\MarketplaceEconomics\Exception\InvalidSelfBuyoutException;
use App\MarketplaceEconomics\Exception\SelfBuyoutNotFoundException;
use App\MarketplaceEconomics\Facade\MarketplaceEconomicsFacadeInterface;
use App\MarketplaceEconomics\Infrastructure\Query\EconomicsStore;
use App\MarketplaceEconomics\Infrastructure\Query\SelfBuyoutStore;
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
use App\Tests\Builders\Marketplace\MarketplaceSaleBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class SelfBuyoutsTest extends IntegrationTestCase
{
    private const DATE = '2026-11-10';

    private Company $company;
    private MarketplaceListing $listing;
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
        $company = $this->company = CompanyBuilder::aCompany()->withId($this->companyId)->withOwner($owner)->build();
        $foreignOwner = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail('sb-f-'.$this->companyId.'@example.test')->build();
        $foreign = CompanyBuilder::aCompany()->withId(Uuid::uuid7()->toString())->withOwner($foreignOwner)->build();
        $listing = $this->listing = MarketplaceListingBuilder::aListing()->withId($this->listingId)->forCompany($company)->withMarketplace(MarketplaceType::OZON)->withMarketplaceSku('701')->build();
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

    #[TestWith([3, 95, 245])]
    #[TestWith([-7, 85, 235])]
    public function testUnitReversesLastMileAndPartnerDropoffFromOtherCosts(int $partner, int $delivery, int $expense): void
    {
        $day = new \DateTimeImmutable(self::DATE);
        $listing = $this->listing;
        $company = $this->company;
        $this->em->persist(MarketplaceSaleBuilder::aSale()
            ->forCompany($company)->forListing($listing)->withMarketplace(MarketplaceType::OZON)
            ->withQuantity(1)->withTotalRevenue('1000.00')->withSaleDate($day)->withCostPrice('300.00')->build());
        foreach (['ozon_sale_commission' => 150, 'ozon_logistic_direct' => 60, 'ozon_logistic_last_mile' => 25, 'ozon_dropoff' => 7, 'ozon_dropoff_apvz' => $partner] as $code => $amount) {
            $category = (new MarketplaceCostCategory(Uuid::uuid7()->toString(), $company, MarketplaceType::OZON))
                ->setCode($code)->setName($code);
            $this->em->persist($category);
            $this->em->persist((new MarketplaceCost(Uuid::uuid7()->toString(), $company, MarketplaceType::OZON, $category))
                ->setListing($listing)->setAmount((string) abs($amount))->setCostDate($day)
                ->setOperationType($amount < 0 ? MarketplaceCostOperationType::STORNO : MarketplaceCostOperationType::CHARGE));
        }
        $this->em->flush();
        $this->canon(1, dropoff: 7 + $partner);
        $this->save(new SelfBuyoutInput($this->listingId, $day, 1));
        $this->refresh();
        $result = $this->container(UnitExtendedQuery::class)
            ->execute($this->companyId, 'ozon', self::DATE, self::DATE, withTagSummary: true, selfBuyouts: true);
        foreach ([$result['items'][0], $result['totals'], $result['tagSummary'][0]] as $row) {
            self::assertEquals([0, 0, $delivery, $expense, -$expense], [$row['logistics'], $row['otherCosts'], $row['buyoutLogistics'], $row['buyoutExpense'], $row['profit']]);
            self::assertEquals([300, 0], [$row['buyoutCostPrice'], $row['costPriceTotal']], 'возврат себестоимости виден отдельно');
        }
        foreach ([$result['items'][0], $result['totals']] as $row) {
            self::assertEquals([300, 0], [$row['costPriceSold'], $row['costPriceReturns']]);
        }
        // сверка: вкладка «Самовыкупы», «Экономика SKU» и Unit Extended — одна сумма
        $totals = $this->container(SelfBuyoutStore::class)->totals($this->companyId, $day, $day, RefreshEconomicsDayAction::RULES_VERSION);
        $metrics = $this->container(SkuEconomicsQuery::class)->byListing($this->companyId, $day, $day)[$this->listingId];
        self::assertSame([30000, 30000, 1, 0], [$totals->costPriceReturnMinor, $metrics->costPriceSelfBuyout, $totals->quantity, $totals->withoutCostPrice]);
        $summary = $this->container(WidgetSummaryQuery::class)
            ->getSummary($this->companyId, 'ozon', $day, $day, selfBuyouts: true);
        $groups = array_column($summary['widgetGroups'], 'netAmount', 'serviceGroup');
        self::assertEquals([0, 0, -$expense], [$groups['Логистика'], $groups['Прочие'], $summary['profit']]);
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

    public function testMarksOfBothPurposesSplitPromotionAndKeepMargin(): void
    {
        $day = new \DateTimeImmutable(self::DATE);
        $this->canon(3);
        $metrics = fn (bool $allocated = true) => $this->container(SkuEconomicsQuery::class)->byListing($this->companyId, ...[...$this->period(), null, null, ['2026-11' => 20], $allocated])[$this->listingId];
        $this->save(new SelfBuyoutInput($this->listingId, $day, 2));
        $this->refresh();
        $before = $metrics();
        $this->save(new SelfBuyoutInput($this->listingId, $day, 1), new SelfBuyoutInput($this->listingId, $day, 1, purpose: SelfBuyoutPurpose::GOODS_RETURN));
        $this->refresh();

        foreach ([true, false] as $allocated) {
            $m = $metrics($allocated);
            // каждая цель: 850 ₽ перенесено − 1000 ₽ оплата − НДС своей выручки
            self::assertSame([2, -15000 - 16667, -15000 - 16666], [$m->selfBuyoutQty, $m->ads, $m->goodsReturn]);
            self::assertSame([$before->md2(), $before->selfBuyout, $before->vat, $before->costPriceSelfBuyout], [$m->md2(), $m->selfBuyout, $m->vat, $m->costPriceSelfBuyout], 'прибыль не зависит от цели');
        }
        $direct = $this->facade()->directSelfBuyouts($this->companyId, ...[...$this->period(), 'ozon', ['2026-11' => 20]])[$this->listingId][self::DATE];
        self::assertSame([2, 1, 63333, 31666], [$direct->quantity, $direct->goodsReturnQuantity, $direct->expense, $direct->goodsReturnExpense]);
        $rows = array_map(SelfBuyoutStore::row(...), $this->container(SelfBuyoutStore::class)->listQuery($this->companyId, $day, $day, RefreshEconomicsDayAction::RULES_VERSION)->executeQuery()->fetchAllAssociative());
        self::assertSame([[SelfBuyoutPurpose::GOODS_RETURN, 1, 100000, 30000], [SelfBuyoutPurpose::PROMOTION, 1, 100000, 30000]],
            array_map(static fn ($r): array => [$r->purpose, $r->matchedQuantity, $r->revenueMinor, $r->costPriceReturnMinor], $rows));
        $totals = $this->container(SelfBuyoutStore::class)->totals($this->companyId, $day, $day, RefreshEconomicsDayAction::RULES_VERSION);
        self::assertSame([2, 200000, 60000], [$totals->quantity, $totals->revenueMinor, $totals->costPriceReturnMinor]);
        // «Как в отчёте МП» и гейт канона новых ключей не видят
        $plain = $this->container(SkuEconomicsQuery::class)->byListing($this->companyId, ...[...$this->period(), null, null, [], true, false])[$this->listingId];
        self::assertSame([3, 300000, 0, 0], [$plain->salesQty, $plain->revenue, $plain->selfBuyout, $plain->goodsReturn]);
        self::assertSame(Command::SUCCESS, $this->health());
    }

    #[TestWith(['self_buyout', 'Самовыкупы: 1 шт. на 1 000 ₽ — не в продажах, в продвижении'])]
    #[TestWith(['self_buyout_return', 'Самовыкупы: 1 шт. на 1 000 ₽ — не в продажах, из них возврат товара 1 000 ₽ — не в продвижении'])]
    public function testWeeklyReportNamesPurposeOfSelfBuyouts(string $key, string $expected): void
    {
        $total = new SkuMetrics();
        $total->add('self_buyout', EconomicsLevel::EXTERNAL, -100000, 1, $key);
        $day = new \DateTimeImmutable(self::DATE);
        $summary = WeeklyEconomicsSummary::fromReport(new SkuEconomicsReport($day, $day, $day, $day, [], null, $total, new SkuMetrics(), [], 7, 0));

        $text = $this->container(\Twig\Environment::class)->render('notifications/email/economics_weekly_report.txt.twig', ['summary' => $summary]);

        self::assertStringContainsString($expected, (string) preg_replace('/[^\S\n]+/u', ' ', $text));
    }

    /** Две цели по одной цене: список делит продажи так же, как расчёт дня, — продвижение первым. */
    public function testListSplitsSamePriceBetweenPurposes(): void
    {
        $this->mixedPrices();
        $day = new \DateTimeImmutable(self::DATE);
        $this->save(
            new SelfBuyoutInput($this->listingId, $day, 1, salePriceMinor: 39000, purpose: SelfBuyoutPurpose::GOODS_RETURN),
            new SelfBuyoutInput($this->listingId, $day, 1, salePriceMinor: 39000, purpose: SelfBuyoutPurpose::PROMOTION),
            new SelfBuyoutInput($this->listingId, $day, 1, salePriceMinor: 500000, purpose: SelfBuyoutPurpose::GOODS_RETURN),
        );
        $this->refresh();
        $store = $this->container(SelfBuyoutStore::class);
        $rows = $this->container(\App\MarketplaceEconomics\Application\Service\SelfBuyoutSales::class)->describe($this->companyId,
            array_values(array_map($store::row(...), $store->listQuery($this->companyId, $day, $day, RefreshEconomicsDayAction::RULES_VERSION)->fetchAllAssociative())));

        self::assertSame([['goods_return', 39000, 0, null], ['promotion', 39000, 1, 39000], ['goods_return', 500000, 1, 500000]],
            array_map(static fn ($row): array => [$row->purpose->value, $row->salePriceMinor, $row->matchedQuantity, $row->revenueMinor], $rows));
    }

    public function testRowWithoutPurposeKeepsPurposeOfExistingMark(): void
    {
        $day = new \DateTimeImmutable(self::DATE);
        $marks = fn (): array => $this->connection->fetchAllKeyValue('SELECT purpose, quantity FROM me_self_buyout WHERE company_id = ? ORDER BY purpose', [$this->companyId]);
        $this->save(new SelfBuyoutInput($this->listingId, $day, 1));
        self::assertSame(['promotion' => 1], $marks(), 'новая без цели — продвижение');

        $id = (string) $this->connection->fetchOne('SELECT id FROM me_self_buyout WHERE company_id = ?', [$this->companyId]);
        $this->save(new SelfBuyoutInput($this->listingId, $day, 1, id: $id, purpose: SelfBuyoutPurpose::GOODS_RETURN));
        self::assertSame(['goods_return' => 1], $marks(), 'цель изменена у отметки, а не заведена вторая');
        self::assertSame(['promotion', 'goods_return'], json_decode((string) $this->connection->fetchOne("SELECT diff FROM audit_log WHERE company_id = ? AND entity_id = ? AND action = 'UPDATE'", [$this->companyId, $id]), true)['purpose']);

        // повторная загрузка прежнего файла без цели
        $this->save(new SelfBuyoutInput($this->listingId, $day, 2));
        $this->save(new SelfBuyoutInput($this->listingId, $day, 2));
        self::assertSame(['goods_return' => 2], $marks());

        // цена уточняет обе отметки дня одним пакетом, одну из двух — нельзя
        $this->save(new SelfBuyoutInput($this->listingId, $day, 1, purpose: SelfBuyoutPurpose::PROMOTION));
        self::assertSame(['goods_return' => 2, 'promotion' => 1], $marks());
        // правка обеих по id без цели: у каждой остаётся своя
        $other = (string) $this->connection->fetchOne('SELECT id FROM me_self_buyout WHERE company_id = ? AND id <> ?', [$this->companyId, $id]);
        $this->save(new SelfBuyoutInput($this->listingId, $day, 5, id: $other), new SelfBuyoutInput($this->listingId, $day, 6, id: $id));
        self::assertSame(['goods_return' => 6, 'promotion' => 5], $marks());
        $this->save(new SelfBuyoutInput($this->listingId, $day, 1, id: $other), new SelfBuyoutInput($this->listingId, $day, 2, id: $id));
        foreach ([
            'вторая осталась без цены' => [new SelfBuyoutInput($this->listingId, $day, 1, salePriceMinor: 39000, purpose: SelfBuyoutPurpose::PROMOTION)],
            'цель занята другой отметкой' => [new SelfBuyoutInput($this->listingId, $day, 1, id: $id, purpose: SelfBuyoutPurpose::PROMOTION)],
            'без цели и с той же целью' => [new SelfBuyoutInput($this->listingId, $day->modify('-1 day'), 1), new SelfBuyoutInput($this->listingId, $day->modify('-1 day'), 1, purpose: SelfBuyoutPurpose::PROMOTION)],
        ] as $case => $batch) {
            try {
                $this->save(...$batch);
                self::fail($case);
            } catch (InvalidSelfBuyoutException) {
            }
            self::assertSame(['goods_return' => 2, 'promotion' => 1], $marks(), $case);
        }
        $this->save(
            new SelfBuyoutInput($this->listingId, $day, 1, salePriceMinor: 39000, purpose: SelfBuyoutPurpose::PROMOTION),
            new SelfBuyoutInput($this->listingId, $day, 2, salePriceMinor: 39000, purpose: SelfBuyoutPurpose::GOODS_RETURN),
        );
        self::assertSame(['goods_return' => 2, 'promotion' => 1], $marks());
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

    public function testPriceRefinesUnpricedMarkAndDifferentPricesOfDayAreCountedOnce(): void
    {
        $this->mixedPrices();
        $day = new \DateTimeImmutable(self::DATE);
        $this->save(new SelfBuyoutInput($this->listingId, $day, 1, 1000));
        $this->refresh();
        self::assertSame(['external' => [-269500 - 1000, 1], 'md2' => [269500, 0]], $this->selfBuyoutLines(), 'без цены — средняя дня');
        $id = $this->marks()[0]['id'];

        $priced = new SelfBuyoutInput($this->listingId, $day, 1, 1000, salePriceMinor: 39000);
        $this->save($priced);
        $this->save($priced);
        self::assertSame([['id' => $id, 'sale_price_minor' => 39000]], $this->marks(), 'цена уточняет отметку, а не добавляет вторую; повтор ничего не меняет');
        $this->refresh();
        self::assertSame(['external' => [-39000 - 1000, 1], 'md2' => [39000, 0]], $this->selfBuyoutLines());

        // вторая цена того же дня, товар не вернулся: Unit Extended получает сумму обеих отметок, а не удвоенную
        $this->save(new SelfBuyoutInput($this->listingId, $day, 1, 0, false, 500000));
        $this->refresh();
        self::assertSame([39000, 500000], array_column($this->marks(), 'sale_price_minor'));
        [$from, $to] = $this->period();
        // в списке у каждой отметки — её цена и её доля себестоимости, вместе — итог дня
        $store = $this->container(SelfBuyoutStore::class);
        $rows = $this->container(\App\MarketplaceEconomics\Application\Service\SelfBuyoutSales::class)->describe($this->companyId,
            array_values(array_map($store::row(...), $store->listQuery($this->companyId, $from, $to, RefreshEconomicsDayAction::RULES_VERSION)->fetchAllAssociative())));
        self::assertSame([[39000, 30000], [500000, 30000]], array_map(static fn ($row): array => [$row->revenueMinor, $row->costPriceReturnMinor], $rows));
        $totals = $store->totals($this->companyId, $from, $to, RefreshEconomicsDayAction::RULES_VERSION);
        self::assertSame([2, 539000, 60000, 0], [$totals->quantity, $totals->revenueMinor, $totals->costPriceReturnMinor, $totals->withoutCostPrice]);
        $a = $this->facade()->directSelfBuyouts($this->companyId, $from, $to, 'ozon', [])[$this->listingId][self::DATE];
        self::assertSame([true, 2, 539000, 539000, 60000, 30000, 1000, 31000], [$a->priced, $a->quantity, $a->revenue, $a->buyerPrice, $a->costPrice, $a->loss, $a->fee, $a->expense]);
        self::assertSame(Command::SUCCESS, $this->health());
    }

    public function testListSplitsDayBetweenMarksToKopeck(): void
    {
        $sale = fn (int $minor, int $qty, string $ref): OperationInput => new OperationInput(OperationKind::SALE, 'ozon:field:seller_price', Money::fromMinor($minor, 'RUB'), [$ref], $this->listingId, $qty);
        $operations = $this->container(MarketplaceOperationsFacadeInterface::class);
        $this->connection->transactional(fn () => $operations->replaceDay(new DayOperations($this->companyId, 'ozon', 'cabinet-1', new \DateTimeImmutable(self::DATE), 'test', [$sale(10000, 3, 'p1'), $sale(500000, 1, 'p2')])));
        $day = new \DateTimeImmutable(self::DATE);
        // 3 шт. на 100 ₽ — цена 33,33; у второй цены отмечено больше, чем продано
        $this->save(new SelfBuyoutInput($this->listingId, $day, 3, salePriceMinor: 3333), new SelfBuyoutInput($this->listingId, $day, 5, salePriceMinor: 500000));
        $this->refresh();

        $store = $this->container(SelfBuyoutStore::class);
        $rows = $this->container(\App\MarketplaceEconomics\Application\Service\SelfBuyoutSales::class)->describe($this->companyId,
            array_values(array_map($store::row(...), $store->listQuery($this->companyId, $day, $day, RefreshEconomicsDayAction::RULES_VERSION)->fetchAllAssociative())));
        self::assertSame([[3, 10000, 90000], [1, 500000, 30000]], array_map(static fn ($row): array => [$row->matchedQuantity, $row->revenueMinor, $row->costPriceReturnMinor], $rows));
        $totals = $store->totals($this->companyId, $day, $day, RefreshEconomicsDayAction::RULES_VERSION);
        self::assertSame([4, 510000, 120000], [$totals->quantity, $totals->revenueMinor, $totals->costPriceReturnMinor], 'строки в сумме дают итог');
    }

    public function testEditByIdChangesPriceAndConflictsAreRejected(): void
    {
        $day = new \DateTimeImmutable(self::DATE);
        $this->save(new SelfBuyoutInput($this->listingId, $day, 1, salePriceMinor: 39000), new SelfBuyoutInput($this->listingId, $day, 1, salePriceMinor: 500000));
        [$cheap, $dear] = array_column($this->marks(), 'id');

        $this->save(new SelfBuyoutInput($this->listingId, $day, 1, salePriceMinor: 40000, id: $cheap));
        self::assertSame([['id' => $cheap, 'sale_price_minor' => 40000], ['id' => $dear, 'sale_price_minor' => 500000]], $this->marks());

        $before = $this->marks();
        foreach ([
            'цена занята другой отметкой' => [new SelfBuyoutInput($this->listingId, $day, 1, salePriceMinor: 500000, id: $cheap)],
            'без цены рядом с ценами' => [new SelfBuyoutInput($this->listingId, $day, 1)],
            'правка в «без цены» рядом с ценой' => [new SelfBuyoutInput($this->listingId, $day, 1, id: $cheap)],
            'с ценой и без в одном пакете' => [new SelfBuyoutInput($this->listingId, $day, 1), new SelfBuyoutInput($this->listingId, $day, 1, salePriceMinor: 100)],
        ] as $case => $batch) {
            try {
                $this->save(...$batch);
                self::fail($case);
            } catch (InvalidSelfBuyoutException $e) {
                self::assertStringContainsString('701', $e->getMessage(), $case.': товар назван');
            }
            self::assertSame($before, $this->marks(), $case);
        }
        $this->expectException(SelfBuyoutNotFoundException::class);
        $this->save(new SelfBuyoutInput($this->listingId, $day, 1, salePriceMinor: 1, id: Uuid::uuid7()->toString()));
    }

    #[TestWith([39000, 50000])]
    #[TestWith([50000, 39000])]
    public function testBatchKeepsEditedMarkForItsIdWhateverThePriceOrder(int $newPrice, int $editedPrice): void
    {
        $day = new \DateTimeImmutable(self::DATE);
        $this->save(new SelfBuyoutInput($this->listingId, $day, 1));
        $id = $this->marks()[0]['id'];

        $this->save(new SelfBuyoutInput($this->listingId, $day, 1, salePriceMinor: $newPrice), new SelfBuyoutInput($this->listingId, $day, 1, salePriceMinor: $editedPrice, id: $id));

        $marks = array_column($this->marks(), 'id', 'sale_price_minor');
        self::assertCount(2, $marks);
        self::assertSame($id, $marks[$editedPrice]);
    }

    /** @return list<array{id: string, sale_price_minor: ?int}> */
    private function marks(): array
    {
        return array_map(static fn (array $r): array => ['id' => (string) $r['id'], 'sale_price_minor' => null === $r['sale_price_minor'] ? null : (int) $r['sale_price_minor']],
            $this->connection->fetchAllAssociative('SELECT id, sale_price_minor FROM me_self_buyout WHERE company_id = ? ORDER BY sale_price_minor', [$this->companyId]));
    }

    /** Один день: продажи по 390 ₽ и 5 000 ₽. */
    private function mixedPrices(): void
    {
        $sale = fn (int $minor, string $ref): OperationInput => new OperationInput(OperationKind::SALE, 'ozon:field:seller_price', Money::fromMinor($minor, 'RUB'), [$ref], $this->listingId, 1);
        $facade = $this->container(MarketplaceOperationsFacadeInterface::class);
        $this->connection->transactional(fn () => $facade->replaceDay(new DayOperations($this->companyId, 'ozon', 'cabinet-1', new \DateTimeImmutable(self::DATE), 'test', [$sale(39000, 'p1'), $sale(500000, 'p2')])));
    }

    private function canon(int $sales, int $storageMinor = 0, ?int $dropoff = null): void
    {
        $money = static fn (int $minor): Money => Money::fromMinor($minor, 'RUB');
        $ops = 0 === $storageMinor ? [] : [new OperationInput(OperationKind::STORAGE, 'ozon:field:storage', $money(-$storageMinor), ['st'], null)];
        for ($i = 0; $i < $sales; ++$i) {
            $ops[] = new OperationInput(OperationKind::SALE, 'ozon:field:sale_amount', $money(100000), ['p'.$i], $this->listingId, 1);
            $ops[] = new OperationInput(OperationKind::COMMISSION, 'ozon:field:sale_commission', $money(-15000), ['p'.$i], $this->listingId);
        }
        if (null !== $dropoff) {
            foreach ([[OperationKind::LOGISTICS_TO, 6000], [OperationKind::LOGISTICS_TO_LAST_MILE, 2500], [OperationKind::LOGISTICS_TO_DROPOFF, $dropoff * 100]] as [$kind, $cost]) {
                if (0 === $cost) {
                    continue;
                }
                $ops[] = new OperationInput($kind, 'ozon:field:'.$kind->value, $money(-$cost), [$kind->value], $this->listingId);
            }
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

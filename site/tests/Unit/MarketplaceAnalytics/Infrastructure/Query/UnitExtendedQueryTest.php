<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketplaceAnalytics\Infrastructure\Query;

use App\Company\Facade\CompanyTaxProfileFacadeInterface;
use App\Company\Facade\VatRatesByMonth;
use App\Inventory\Application\DTO\StockOnDateResult;
use App\Inventory\Facade\InventoryFacade;
use App\Marketplace\DTO\ListingCostCategoryAggregateDTO;
use App\Marketplace\DTO\ListingMetaDTO;
use App\Marketplace\DTO\ListingReturnAggregateDTO;
use App\Marketplace\DTO\ListingSalesAggregateDTO;
use App\Marketplace\DTO\ListingTagDTO;
use App\Marketplace\DTO\UnallocatedCostCategoryAggregateDTO;
use App\Marketplace\Facade\CostCategoryCatalogFacade;
use App\Marketplace\Facade\ListingTagFacade;
use App\Marketplace\Facade\MarketplaceFacade;
use App\MarketplaceAds\Facade\MarketplaceAdsFacade;
use App\MarketplaceAnalytics\Application\Service\MarketplaceCostAnalyticsGroupResolver;
use App\MarketplaceAnalytics\Application\Service\OzonOrderAdCoverage;
use App\MarketplaceAnalytics\Infrastructure\Query\UnitExtendedQuery;
use App\MarketplaceEconomics\Application\DTO\DirectSelfBuyout;
use App\MarketplaceEconomics\Facade\MarketplaceEconomicsFacadeInterface;
use App\Shared\Domain\AbcClassificationPolicy;
use DG\BypassFinals;
use PHPUnit\Framework\TestCase;

BypassFinals::allowPaths([
    '*/src/MarketplaceAds/Facade/MarketplaceAdsFacade.php',
    '*/src/Inventory/Facade/InventoryFacade.php',
    '*/src/Marketplace/Facade/ListingTagFacade.php',
]);

final class UnitExtendedQueryTest extends TestCase
{
    use \App\Tests\Support\Mock\MocksFinalClasses;

    private const COMPANY_ID = '11111111-1111-1111-1111-111111111111';
    private const PERIOD_FROM = '2026-04-01';
    private const PERIOD_TO = '2026-04-30';

    private MarketplaceFacade $marketplaceFacade;
    private MarketplaceAdsFacade $adsFacade;
    private InventoryFacade $inventoryFacade;
    private ListingTagFacade $listingTagFacade;
    private UnitExtendedQuery $query;

    /** @var array<string, list<string>> listingId => tagIds */
    private array $tagsByListing = [];
    /** @var array{list<string>, bool}|null */
    private ?array $lastListingIdsByTagsCall = null;

    /** @var array<string, ListingSalesAggregateDTO> */
    private array $salesAggregates = [];
    /** @var array<string, ListingReturnAggregateDTO> */
    private array $returnAggregates = [];
    /** @var array<string, list<ListingCostCategoryAggregateDTO>> */
    private array $costAggregates = [];
    /** @var array<string, ListingMetaDTO> */
    private array $listingMeta = [];
    /** @var list<UnallocatedCostCategoryAggregateDTO> */
    private array $unallocatedAggregates = [];
    /** @var array<string, float> */
    private array $stockQtyByListing = [];
    /** @var array{string, \DateTimeImmutable, ?string}|null */
    private ?array $lastStockCall = null;
    /** @var array<string, string> */
    private array $staleStockSources = [];
    /** @var array<string, string> */
    private array $adSpendByListing = [];
    private string $totalAdSpend = '0';
    /** @var array{string, \DateTimeImmutable, \DateTimeImmutable, ?string}|null */
    private ?array $lastAdSpendCall = null;
    /** @var array{string, \DateTimeImmutable, \DateTimeImmutable, ?string}|null */
    private ?array $lastTotalAdSpendCall = null;
    /** @var array<string, string> listingId => себестоимость по истории цен */
    private array $historyCostByListing = [];
    /** @var array{array<array-key, mixed>, \DateTimeImmutable}|null */
    private ?array $lastHistoryCostCall = null;

    private MarketplaceEconomicsFacadeInterface&\PHPUnit\Framework\MockObject\MockObject $economics;

    protected function setUp(): void
    {
        $this->marketplaceFacade = $this->createMock(MarketplaceFacade::class);
        $this->adsFacade = $this->createMock(MarketplaceAdsFacade::class);
        $this->inventoryFacade = $this->createMock(InventoryFacade::class);
        $this->listingTagFacade = $this->createMock(ListingTagFacade::class);
        $this->economics = $this->createMock(MarketplaceEconomicsFacadeInterface::class);
        $this->query = new UnitExtendedQuery(
            $this->marketplaceFacade,
            $this->adsFacade,
            $this->inventoryFacade,
            new MarketplaceCostAnalyticsGroupResolver(new CostCategoryCatalogFacade()),
            $this->listingTagFacade,
            new AbcClassificationPolicy(),
            new OzonOrderAdCoverage($this->adsFacade),
            new VatRatesByMonth($this->createStub(CompanyTaxProfileFacadeInterface::class)),
            $this->economics,
        );

        $this->listingTagFacade->method('list')->willReturn([]);
        $this->listingTagFacade->method('listingIdsByTags')
            ->willReturnCallback(function (string $companyId, array $tagIds, bool $matchAll): array {
                $this->lastListingIdsByTagsCall = [$tagIds, $matchAll];

                $matched = [];
                foreach ($this->tagsByListing as $listingId => $listingTagIds) {
                    $common = array_intersect($tagIds, $listingTagIds);
                    $hit = $matchAll ? count($common) === count($tagIds) : [] !== $common;
                    if ($hit) {
                        $matched[] = $listingId;
                    }
                }

                return $matched;
            });
        $this->listingTagFacade->method('tagsForListings')
            ->willReturnCallback(function (string $companyId, array $listingIds): array {
                $result = [];
                foreach ($listingIds as $listingId) {
                    foreach ($this->tagsByListing[$listingId] ?? [] as $tagId) {
                        $result[$listingId][] = new ListingTagDTO($tagId, 'tag-'.$tagId);
                    }
                }

                return $result;
            });

        $this->marketplaceFacade->method('getSalesAggregatesByListing')
            ->willReturnCallback(fn (): array => $this->salesAggregates);
        $this->marketplaceFacade->method('getReturnAggregatesByListing')
            ->willReturnCallback(fn (): array => $this->returnAggregates);
        $this->marketplaceFacade->method('getCostAggregatesByListing')
            ->willReturnCallback(fn (): array => $this->costAggregates);
        $this->marketplaceFacade->method('getUnallocatedCostAggregates')
            ->willReturnCallback(fn (): array => $this->unallocatedAggregates);
        $this->marketplaceFacade->method('getListingsMetaByIds')
            ->willReturnCallback(fn (): array => $this->listingMeta);
        $this->inventoryFacade->method('getStockQtyByListingOnReportDate')
            ->willReturnCallback(function (
                string $companyId,
                \DateTimeImmutable $reportDate,
                ?string $marketplace = null,
            ): StockOnDateResult {
                $this->lastStockCall = [$companyId, $reportDate, $marketplace];

                return new StockOnDateResult(
                    $this->stockQtyByListing,
                    [] === $this->stockQtyByListing ? [] : ['ozon' => '2026-04-30'],
                    $this->staleStockSources,
                );
            });
        $this->adsFacade->method('getAdSpendByListingForPeriod')
            ->willReturnCallback(function (
                string $companyId,
                \DateTimeImmutable $from,
                \DateTimeImmutable $to,
                ?string $marketplace,
            ): array {
                $this->lastAdSpendCall = [$companyId, $from, $to, $marketplace];

                return $this->adSpendByListing;
            });
        $this->adsFacade->method('getTotalAdCostForPeriod')
            ->willReturnCallback(function (
                string $companyId,
                \DateTimeImmutable $from,
                \DateTimeImmutable $to,
                ?string $marketplace,
            ): string {
                $this->lastTotalAdSpendCall = [$companyId, $from, $to, $marketplace];

                return $this->totalAdSpend;
            });
        $this->marketplaceFacade->method('getCostPricesForListingsOnDate')
            ->willReturnCallback(function (string $companyId, array $listingIds, \DateTimeImmutable $date): array {
                $this->lastHistoryCostCall = [$listingIds, $date];

                return array_intersect_key($this->historyCostByListing, array_flip($listingIds));
            });
    }

    public function testMissingPricesOnAnotherDayDoNotAffectTransfer(): void
    {
        $this->stubSales([new ListingSalesAggregateDTO('l1', 'Товар', 'SKU', 'ozon', '3000.00', 3, '200.00', 2)]);
        self::asInstanceOf($this->marketplaceFacade, \PHPUnit\Framework\MockObject\MockObject::class)->method('getRevenueWithSppByListing')->willReturn([
            'l1' => new \App\Marketplace\DTO\ListingRevenueWithSppDTO('l1', '1680.00', '280.00', 1, 1, [
                '2026-04-01' => ['qty' => 1, 'priced' => 1, 'cost' => 10000, 'sales' => 84000, 'net' => 84000, 'rate' => 20, 'missing' => false],
            ]),
        ]);
        $this->economics->method('directSelfBuyouts')->willReturn([
            'l1' => ['2026-04-01' => new DirectSelfBuyout(1, 100000, 84000, 14000, 10000, 0, 0, 0, 0, 0, -2000)],
        ]);
        $row = $this->query->execute(self::COMPANY_ID, 'ozon', self::PERIOD_FROM, self::PERIOD_TO, selfBuyouts: true)['items'][0];
        self::assertSame([100.0, 840.0, 140.0, -20.0], [$row['costPriceUnit'], $row['revenueWithSpp'], $row['vat'], $row['buyoutExpense']]);
        $group = array_column($row['allCostsBreakdown'], null, 'serviceGroup')['Самовыкупы · Расходы'];
        self::assertSame([980.0, 1000.0, -20.0], [$group['costsAmount'], $group['stornoAmount'], $group['netAmount']]);
        self::assertSame(
            ['Оплата за товар' => 840.0, 'Выручка самовыкупов' => -1000.0, 'НДС' => 140.0],
            array_column($group['categories'], 'netAmount', 'name'),
        );
    }

    public function testDirectBuyoutsAreChargedOnce(): void
    {
        $this->stubSales([new ListingSalesAggregateDTO('l1', 'Товар', 'SKU', 'ozon', '2000.00', 2, '600.00', 2)]);
        self::asInstanceOf($this->marketplaceFacade, \PHPUnit\Framework\MockObject\MockObject::class)->method('getRevenueWithSppByListing')->willReturn([
            'l1' => new \App\Marketplace\DTO\ListingRevenueWithSppDTO('l1', '2000.00', '0', 0, 0, [
                '2026-04-01' => ['qty' => 2, 'priced' => 2, 'cost' => 60000, 'sales' => 200000, 'net' => 200000, 'rate' => 0, 'missing' => false],
            ]),
        ]);
        $this->economics->expects(self::once())->method('directSelfBuyouts')->willReturn([
            'l1' => ['2026-04-01' => new DirectSelfBuyout(1, 100000, 100000, 0, 30000, 15000, 0, 0, 5000, 0, 20000)],
        ]);
        $this->stubCosts(['l1' => [new ListingCostCategoryAggregateDTO('l1', 'ozon_sale_commission', 'Комиссия', '300.00', '300.00', '0.00')]]);
        self::assertArrayNotHasKey('buyoutQty', $this->execute()['totals']);
        $result = $this->query->execute(self::COMPANY_ID, 'ozon', self::PERIOD_FROM, self::PERIOD_TO, withTagSummary: true, selfBuyouts: true);
        foreach ([$result['items'][0], $result['totals'], $result['tagSummary'][0]] as $row) {
            self::assertSame([1, 1000.0, 300.0, 150.0, 350.0], [$row['quantity'], $row['revenue'], $row['costPriceTotal'], $row['commission'], $row['profit']]);
            self::assertSame([1, 50.0, 200.0, 20.0], [$row['buyoutQty'] ?? null, $row['buyoutShare'] ?? null, $row['buyoutExpense'] ?? null, $row['promotionDrr'] ?? null]);
            self::assertSame(200.0, $row['buyoutPayment'] - $row['buyoutRevenue'] + $row['buyoutCommission'] + $row['buyoutLogistics'] + $row['buyoutAcquiring'] + $row['buyoutVat'] + $row['buyoutFee'] + $row['buyoutLoss']);
        }
    }

    public function testRowFormulaWithAdSpend(): void
    {
        $this->stubSales([
            new ListingSalesAggregateDTO('l-1', 'Товар', 'SKU-1', 'ozon', '1000.00', 5, '300.00', 5),
        ]);
        $this->stubAdSpend(['l-1' => '150.00']);
        $this->stubTotalAdSpend('150.00');

        $result = $this->execute();

        $row = $this->findRow($result['items'], 'l-1');
        self::assertNotNull($row);
        self::assertSame(150.0, $row['adSpend']);
        // totalCosts = commission(0) + logistics(0) + otherCosts(0) + adSpend(150) = 150
        self::assertSame(150.0, $row['totalCosts']);
        // profit = revenue(1000) - returns(0) - costPrice(300) - 0 - 0 - 0 - adSpend(150) = 550
        self::assertSame(550.0, $row['profit']);
        // profitUnit = profit(550) / netSoldQty(quantity 5 - returns 0) = 110.0
        self::assertSame(110.0, $row['profitUnit']);
        self::assertSame(110.0, $result['totals']['profitUnit']);
        // drrPercent = 150 / 1000 * 100 = 15.0
        self::assertSame(15.0, $row['drrPercent']);
        // marginPercent = 550 / 1000 * 100 = 55.0
        self::assertSame(55.0, $row['marginPercent']);
        // roiPercent = 550 / 300 * 100 = 183.3
        self::assertSame(183.3, $row['roiPercent']);
        // Остаток по этому листингу не загружался — значение неизвестно, а не ноль.
        self::assertNull($row['stockQty']);
        self::assertNull($row['stockCapitalRub']);
    }

    public function testReturnedUnitsGiveBackTheirCostPrice(): void
    {
        // Регрессия 23.11: возврат вычитал выручку, а себестоимость возвращённых единиц оставалась
        // в расходах. Как в ОПиУ (sale_cost_price − return_cost_price) и «Экономике SKU».
        $this->stubSales([
            new ListingSalesAggregateDTO('l-1', 'Товар', 'SKU-1', 'ozon', '1000.00', 5, '300.00', 5),
        ]);
        $this->stubReturns([
            new ListingReturnAggregateDTO('l-1', '200.00', 1, '60.00'),
        ]);

        $result = $this->execute();
        $row = $this->findRow($result['items'], 'l-1');

        self::assertNotNull($row);
        self::assertSame(240.0, $row['costPriceTotal']);
        // Себестоимость единицы — по проданным единицам, возврат её не меняет.
        self::assertSame(60.0, $row['costPriceUnit']);
        // profit = 1000 − 200 − (300 − 60) = 560
        self::assertSame(560.0, $row['profit']);
        self::assertSame(240.0, $result['totals']['costPriceTotal']);
        foreach ([$row, $result['totals']] as $split) {
            self::assertSame([300.0, 60.0], [$split['costPriceSold'], $split['costPriceReturns']], 'из чего сложилась себестоимость');
        }
        self::assertSame(560.0, $result['totals']['profit']);
    }

    public function testTagFilterNarrowsItemsAndTotals(): void
    {
        $this->stubSales([
            new ListingSalesAggregateDTO('l-winter', 'Зимний', 'SKU-W', 'ozon', '1000.00', 5, '300.00', 5),
            new ListingSalesAggregateDTO('l-summer', 'Летний', 'SKU-S', 'ozon', '2000.00', 8, '500.00', 8),
        ]);
        $this->stubAdSpend(['l-winter' => '150.00', 'l-summer' => '400.00']);
        $this->stubTotalAdSpend('999.00'); // full-period value must NOT leak into filtered totals
        $this->stubTags([
            'l-winter' => ['t-winter'],
            'l-summer' => ['t-summer'],
        ]);

        $result = $this->execute(['t-winter']);

        // Only the winter listing survives the filter.
        self::assertCount(1, $result['items']);
        self::assertSame('l-winter', $result['items'][0]['listingId']);

        // Totals reflect only the filtered listing.
        self::assertSame(1000.0, $result['totals']['revenue']);

        // adSpend = sum of per-row attributed spend on tagged listings (150), not the
        // full-period 999 from getTotalAdCostForPeriod().
        self::assertSame(150.0, $result['totals']['adSpend']);
        self::assertNull($this->lastTotalAdSpendCall, 'getTotalAdCostForPeriod must not be called when tags filter is active');

        // profit = 1000 - 0 - 300 - 0 - 0 - 0 - 150 = 550
        self::assertSame(550.0, $result['totals']['profit']);
        self::assertSame(15.0, $result['totals']['drrPercent']);
    }

    public function testWithoutTagFilterTotalsUseFullPeriodAdSpend(): void
    {
        $this->stubSales([
            new ListingSalesAggregateDTO('l-1', 'Товар', 'SKU-1', 'ozon', '1000.00', 5, '300.00', 5),
        ]);
        $this->stubAdSpend(['l-1' => '150.00']);
        $this->stubTotalAdSpend('999.00');

        $result = $this->execute();

        // No tag filter → parity with /marketplace-ads/efficiency: full-period ad cost.
        self::assertSame(999.0, $result['totals']['adSpend']);
        self::assertNotNull($this->lastTotalAdSpendCall);
    }

    public function testUnallocatedCostsFormSeparateRowAndEnterTotals(): void
    {
        $this->stubSales([
            new ListingSalesAggregateDTO('l-1', 'Товар', 'SKU-1', 'ozon', '1000.00', 5, '300.00', 5),
        ]);
        $this->stubCosts([
            'l-1' => [new ListingCostCategoryAggregateDTO('l-1', 'ozon_sale_commission', 'Комиссия', '100.00', '100.00', '0.00')],
        ]);
        $this->unallocatedAggregates = [
            new UnallocatedCostCategoryAggregateDTO('ozon', 'ozon_sale_commission', 'Комиссия', '30.00', '30.00', '0.00'),
            new UnallocatedCostCategoryAggregateDTO('ozon', 'ozon_marketing_action', 'Маркетинговые акции', '200.00', '210.00', '10.00'),
        ];
        $this->stubTotalAdSpend('0');

        $result = $this->execute();

        // Строка не становится листингом: в items её нет.
        self::assertCount(1, $result['items']);
        $row = $result['unallocated'];
        self::assertNotNull($row);
        self::assertSame(30.0, $row['commission']);
        self::assertSame(0.0, $row['otherCosts']);
        self::assertSame(200.0, $row['adSpend']);
        self::assertSame(230.0, $row['totalCosts']);
        self::assertSame(-230.0, $row['profit']);

        // Итого = листинги + строка: комиссия 100 + 30, реклама 200.
        self::assertSame(130.0, $result['totals']['commission']);
        self::assertSame(0.0, $result['totals']['otherCosts']);
        self::assertSame(200.0, $result['totals']['adSpend']);
        self::assertSame(330.0, $result['totals']['totalCosts']);
        // profit = 1000 − 300 − 130 − 200 = 370; прибыль строк 700 + (−230) + … сходится.
        self::assertSame(370.0, $result['totals']['profit']);
        self::assertSame(
            $result['totals']['profit'],
            round(array_sum(array_column($result['items'], 'profit')) + $row['profit'], 2),
        );
    }

    public function testNoUnallocatedRowUnderTagFilterOrWithoutCosts(): void
    {
        $this->stubSales([
            new ListingSalesAggregateDTO('l-1', 'Товар', 'SKU-1', 'ozon', '1000.00', 5, '300.00', 5),
        ]);
        $this->stubTags(['l-1' => ['t-1']]);
        $this->unallocatedAggregates = [
            new UnallocatedCostCategoryAggregateDTO('ozon', 'ozon_marketing_action', 'Маркетинговые акции', '200.00', '200.00', '0.00'),
        ];

        $filtered = $this->execute(['t-1']);
        self::assertNull($filtered['unallocated']);
        // Под тегами затраты без товара к тегу не относятся — totals без них.
        self::assertSame(0.0, $filtered['totals']['otherCosts']);
        self::assertSame(700.0, $filtered['totals']['profit']);

        $this->unallocatedAggregates = [];
        self::assertNull($this->execute()['unallocated']);
    }

    public function testTagFilterMatchAllRequiresEveryTag(): void
    {
        $this->stubSales([
            new ListingSalesAggregateDTO('l-both', 'Оба', 'SKU-B', 'ozon', '1000.00', 5, '300.00', 5),
            new ListingSalesAggregateDTO('l-one', 'Один', 'SKU-O', 'ozon', '2000.00', 8, '500.00', 8),
        ]);
        $this->stubTags([
            'l-both' => ['t-a', 't-b'],
            'l-one' => ['t-a'],
        ]);

        $result = $this->execute(['t-a', 't-b'], true);

        self::assertSame([true], [$this->lastListingIdsByTagsCall[1]]);
        self::assertCount(1, $result['items']);
        self::assertSame('l-both', $result['items'][0]['listingId']);
    }

    public function testRowCarriesTags(): void
    {
        $this->stubSales([
            new ListingSalesAggregateDTO('l-1', 'Товар', 'SKU-1', 'ozon', '1000.00', 5, '300.00', 5),
        ]);
        $this->stubTags(['l-1' => ['t-1']]);

        $result = $this->execute();

        $row = $this->findRow($result['items'], 'l-1');
        self::assertNotNull($row);
        self::assertSame([['id' => 't-1', 'name' => 'tag-t-1']], $row['tags']);
    }

    public function testTagSummaryOmittedWithoutFlag(): void
    {
        $this->stubSales([
            new ListingSalesAggregateDTO('l-1', 'Товар', 'SKU-1', 'ozon', '1000.00', 5, '300.00', 5),
        ]);
        $this->stubTags(['l-1' => ['t-1']]);

        $result = $this->execute();

        self::assertSame([], $result['tagSummary']);
    }

    public function testTagSummaryDoubleCountsMultiTaggedListingAndSeparatesUntagged(): void
    {
        $this->stubSales([
            // l-both несёт оба тега → его выручка попадёт и в t-a, и в t-b.
            new ListingSalesAggregateDTO('l-both', 'Оба', 'SKU-B', 'ozon', '1000.00', 5, '300.00', 5),
            new ListingSalesAggregateDTO('l-a', 'Только A', 'SKU-A', 'ozon', '400.00', 2, '100.00', 2),
            new ListingSalesAggregateDTO('l-none', 'Без тегов', 'SKU-N', 'ozon', '200.00', 1, '50.00', 1),
        ]);
        $this->stubAdSpend(['l-both' => '100.00']);
        $this->stubStockQty([
            'l-both' => 10.0,
            'l-a' => 4.0,
            'l-none' => 3.0,
        ]);
        $this->stubTags([
            'l-both' => ['t-a', 't-b'],
            'l-a' => ['t-a'],
        ]);

        $summary = $this->execute(withTagSummary: true)['tagSummary'];

        $tagA = $this->findTagSummaryRow($summary, 't-a');
        $tagB = $this->findTagSummaryRow($summary, 't-b');
        $untagged = $this->findTagSummaryRow($summary, null);

        self::assertNotNull($tagA);
        self::assertNotNull($tagB);
        self::assertNotNull($untagged);

        // t-a = l-both + l-a: revenue 1400, две позиции.
        self::assertSame(2, $tagA['listingsCount']);
        self::assertSame(1400.0, $tagA['revenue']);
        self::assertSame(800.0, $tagA['stockCapitalRub']);

        // t-b = только l-both: revenue 1000. Двойной счёт: l-both учтён и в t-a, и в t-b.
        self::assertSame(1, $tagB['listingsCount']);
        self::assertSame(1000.0, $tagB['revenue']);
        self::assertSame(600.0, $tagB['stockCapitalRub']);

        // Untagged = l-none отдельно.
        self::assertSame(1, $untagged['listingsCount']);
        self::assertSame(200.0, $untagged['revenue']);
        self::assertSame(150.0, $untagged['stockCapitalRub']);
        self::assertNull($untagged['tagId']);

        // profit t-b = 1000 - 0 - 300 - 0 - 0 - 0 - adSpend(100) = 600; margin = 60%.
        self::assertSame(600.0, $tagB['profit']);
        self::assertSame(60.0, $tagB['marginPercent']);
    }

    public function testAbcClassesUseNetRevenueAndProfitOverWholeSetBeforeSearch(): void
    {
        $this->stubSales([
            // Нетто-выручка: l-big 900, l-mid 100, l-loss 50. Прибыль: 600, 30, −150.
            new ListingSalesAggregateDTO('l-big', 'Большой', 'SKU-BIG', 'ozon', '1000.00', 10, '300.00', 10),
            new ListingSalesAggregateDTO('l-mid', 'Средний', 'SKU-MID', 'ozon', '100.00', 2, '70.00', 2),
            new ListingSalesAggregateDTO('l-loss', 'Убыточный', 'SKU-LOSS', 'ozon', '50.00', 1, '200.00', 1),
        ]);
        $this->stubReturns([
            new ListingReturnAggregateDTO('l-big', '100.00', 1),
        ]);
        $this->stubStockQty(['l-stock' => 5.0]);

        $result = $this->execute();
        $big = $this->findRow($result['items'], 'l-big');
        $mid = $this->findRow($result['items'], 'l-mid');
        $loss = $this->findRow($result['items'], 'l-loss');
        $stock = $this->findRow($result['items'], 'l-stock');

        self::assertNotNull($big);
        self::assertNotNull($mid);
        self::assertNotNull($loss);
        self::assertNotNull($stock);
        // Выручка: доля до l-mid = 900/1050 ≈ 85.7% → B, до l-loss ≈ 95.2% → C.
        self::assertSame('A', $big['abcRevenue']);
        self::assertSame('B', $mid['abcRevenue']);
        self::assertSame('C', $loss['abcRevenue']);
        // Без продаж — вклада нет.
        self::assertSame('C', $stock['abcRevenue']);
        // Прибыль: доля до l-mid = 600/630 ≈ 95.2% → C; убыток и ноль — D.
        self::assertSame('A', $big['abcProfit']);
        self::assertSame('C', $mid['abcProfit']);
        self::assertSame('D', $loss['abcProfit']);
        self::assertSame('D', $stock['abcProfit']);

        // Поиск сужает строки, но не базу классов.
        $searched = $this->execute(search: 'SKU-MID');
        self::assertCount(1, $searched['items']);
        self::assertSame('B', $searched['items'][0]['abcRevenue']);
        self::assertSame('C', $searched['items'][0]['abcProfit']);
    }

    public function testTagSummaryAverageCheckIsComputedFromBucketSums(): void
    {
        $this->stubSales([
            new ListingSalesAggregateDTO('l-1', 'Первый', 'SKU-1', 'ozon', '1000.00', 5, '300.00', 5),
            new ListingSalesAggregateDTO('l-2', 'Второй', 'SKU-2', 'ozon', '300.00', 3, '90.00', 3),
        ]);
        $this->stubReturns([
            new ListingReturnAggregateDTO('l-1', '100.00', 1),
        ]);
        $this->stubTags([
            'l-1' => ['t-a'],
            'l-2' => ['t-a'],
        ]);

        $tagA = $this->findTagSummaryRow($this->execute(withTagSummary: true)['tagSummary'], 't-a');

        self::assertNotNull($tagA);
        // (1300 − 100) / (8 − 1), а не среднее построчных чеков (225 и 100 → 162.5).
        self::assertSame(171.43, $tagA['averageCheckRub']);
    }

    public function testTagSummarySortedByRevenueWithUntaggedLast(): void
    {
        $this->stubSales([
            new ListingSalesAggregateDTO('l-small', 'Мелкий', 'SKU-S', 'ozon', '100.00', 1, '0.00', 1),
            new ListingSalesAggregateDTO('l-big', 'Крупный', 'SKU-B', 'ozon', '5000.00', 10, '0.00', 10),
            new ListingSalesAggregateDTO('l-none', 'Без тегов', 'SKU-N', 'ozon', '9999.00', 1, '0.00', 1),
        ]);
        $this->stubTags([
            'l-small' => ['t-small'],
            'l-big' => ['t-big'],
        ]);

        $summary = $this->execute(withTagSummary: true)['tagSummary'];

        // Крупный тег первым, мелкий вторым, «Без тегов» последним несмотря на большую выручку.
        self::assertSame('t-big', $summary[0]['tagId']);
        self::assertSame('t-small', $summary[1]['tagId']);
        self::assertNull($summary[2]['tagId']);
    }

    public function testRowDrrPercentIsNullWhenRevenueIsZero(): void
    {
        // Listing with cost row but no sales → revenue = 0; adSpend may exist
        $this->stubSales([]);
        $this->stubCosts([
            'l-2' => [
                new ListingCostCategoryAggregateDTO('l-2', 'ozon_other', 'Other', '50.00', '50.00', '0.00'),
            ],
        ]);
        $this->stubMeta([
            new ListingMetaDTO('l-2', 'Без выручки', 'SKU-2', 'ozon'),
        ]);
        $this->stubAdSpend(['l-2' => '40.00']);
        $this->stubTotalAdSpend('40.00');

        $result = $this->execute();

        $row = $this->findRow($result['items'], 'l-2');
        self::assertNotNull($row);
        self::assertSame(0.0, $row['revenue']);
        self::assertSame(40.0, $row['adSpend']);
        self::assertNull($row['drrPercent'], 'revenue = 0 → drrPercent must be null');
        self::assertNull($row['profitUnit'], 'netSoldQty = 0 → profitUnit must be null');
    }

    public function testRowWithoutAdSpendHasZeroAdSpendAndZeroDrr(): void
    {
        $this->stubSales([
            new ListingSalesAggregateDTO('l-3', 'Без РР', 'SKU-3', 'ozon', '500.00', 2, '100.00', 2),
        ]);
        $this->stubMeta([
            new ListingMetaDTO('l-3', 'Без РР', 'SKU-3', 'ozon', 'SUP-3'),
        ]);
        // No ad spend for this listing
        $this->stubAdSpend([]);
        $this->stubTotalAdSpend('0');

        $result = $this->execute();

        $row = $this->findRow($result['items'], 'l-3');
        self::assertNotNull($row);
        self::assertArrayHasKey('sellerArticle', $row);
        self::assertSame('SUP-3', $row['sellerArticle']);
        self::assertSame('SKU-3', $row['sku']);
        self::assertSame(0.0, $row['adSpend']);
        // revenue > 0, adSpend = 0 → drrPercent = 0.0 (not null)
        self::assertSame(0.0, $row['drrPercent']);
        self::assertSame(500.0, $row['revenue']);
        self::assertSame(400.0, $row['profit']);
        self::assertSame(0.0, $result['totals']['adSpend']);
        self::assertSame(500.0, $result['totals']['revenue']);
        self::assertSame(400.0, $result['totals']['profit']);
    }

    /**
     * Листинг только с рекламой — строка с убытком на её сумму: без строки его реклама под
     * фильтром тегов выпадала из «Итого», а в карточках оставалась (этап 3 #2940).
     */
    public function testListingWithAdSpendOnlyAppearsAsLossRow(): void
    {
        // Sales on l-A, ad spend on l-A AND on l-B (without sales/costs/returns)
        $this->stubSales([
            new ListingSalesAggregateDTO('l-A', 'Товар А', 'SKU-A', 'ozon', '1000.00', 5, '200.00', 5),
        ]);
        $this->stubAdSpend([
            'l-A' => '100.00',
            'l-B' => '777.77', // listing not present in sales/returns/costs
        ]);
        $this->stubTotalAdSpend('877.77');
        $this->listingMeta = [
            'l-B' => new ListingMetaDTO('l-B', 'Товар Б', 'SKU-B', 'ozon', 'SUP-B'),
        ];

        $result = $this->execute();

        $ids = array_map(static fn (array $r): string => (string) $r['listingId'], $result['items']);
        self::assertContains('l-A', $ids);
        self::assertContains('l-B', $ids);
        $row = $this->findRow($result['items'], 'l-B');
        self::assertNotNull($row);
        self::assertSame(777.77, $row['adSpend']);
        self::assertSame(-777.77, $row['profit']);
    }

    public function testTotalsAdSpendComesFromGetTotalAdCostForPeriodNotFromRowsSum(): void
    {
        // Sum of per-row adSpend = 100, but totals.adSpend must equal facade's full value (250)
        // — that's the design decision (parity with /marketplace-ads/efficiency totals).
        $this->stubSales([
            new ListingSalesAggregateDTO('l-1', 'Товар', 'SKU-1', 'ozon', '1000.00', 5, '300.00', 5),
        ]);
        $this->stubAdSpend(['l-1' => '100.00']);
        $this->stubTotalAdSpend('250.00');

        $result = $this->execute();

        self::assertSame(100.0, $result['items'][0]['adSpend']);
        self::assertSame(250.0, $result['totals']['adSpend']);
        // totals.totalCosts = commission(0) + logistics(0) + otherCosts(0) + 250 = 250
        self::assertSame(250.0, $result['totals']['totalCosts']);
        // totals.profit = revenue(1000) - returns(0) - costPrice(300) - 0 - 0 - 0 - 250 = 450
        self::assertSame(450.0, $result['totals']['profit']);
        // totals.drrPercent = 250 / 1000 * 100 = 25.0
        self::assertSame(25.0, $result['totals']['drrPercent']);
        // marginPercent = 450 / 1000 * 100 = 45.0
        self::assertSame(45.0, $result['totals']['marginPercent']);
        // roiPercent = 450 / 300 * 100 = 150.0
        self::assertSame(150.0, $result['totals']['roiPercent']);
    }

    public function testAverageCommissionAndCacUseNetSoldQuantity(): void
    {
        $this->stubSales([
            new ListingSalesAggregateDTO('l-avg', 'Товар', 'SKU-AVG', 'ozon', '1000.00', 5, '300.00', 5),
        ]);
        $this->stubReturns([
            new ListingReturnAggregateDTO('l-avg', '100.00', 1),
        ]);
        $this->stubCosts([
            'l-avg' => [
                new ListingCostCategoryAggregateDTO('l-avg', 'ozon_sale_commission', 'Комиссия Ozon', '100.00', '100.00', '0.00'),
            ],
        ]);
        $this->stubAdSpend(['l-avg' => '80.00']);
        $this->stubTotalAdSpend('120.00');

        $result = $this->execute();
        $row = $this->findRow($result['items'], 'l-avg');

        self::assertNotNull($row);
        self::assertSame(1, $row['returnsQuantity']);
        // Средний чек — нетто: (1000 − 100) / (5 − 1).
        self::assertSame(225.0, $row['averageCheckRub']);
        self::assertSame(225.0, $result['totals']['averageCheckRub']);
        self::assertSame(25.0, $row['commissionAverageRub']);
        self::assertSame(20.0, $row['cacRub']);
        self::assertSame(1, $result['totals']['returnsQuantity']);
        self::assertSame(25.0, $result['totals']['commissionAverageRub']);
        self::assertSame(30.0, $result['totals']['cacRub']);
    }

    public function testAverageCommissionAndCacAreNullWhenNetSoldQuantityIsNotPositive(): void
    {
        $this->stubSales([
            new ListingSalesAggregateDTO('l-zero-net', 'Товар', 'SKU-ZN', 'ozon', '100.00', 1, '20.00', 1),
        ]);
        $this->stubReturns([
            new ListingReturnAggregateDTO('l-zero-net', '100.00', 1),
        ]);
        $this->stubCosts([
            'l-zero-net' => [
                new ListingCostCategoryAggregateDTO('l-zero-net', 'ozon_sale_commission', 'Комиссия Ozon', '10.00', '10.00', '0.00'),
            ],
        ]);
        $this->stubAdSpend(['l-zero-net' => '5.00']);
        $this->stubTotalAdSpend('5.00');

        $result = $this->execute();
        $row = $this->findRow($result['items'], 'l-zero-net');

        self::assertNotNull($row);
        self::assertNull($row['averageCheckRub']);
        self::assertNull($result['totals']['averageCheckRub']);
        self::assertNull($row['commissionAverageRub']);
        self::assertNull($row['cacRub']);
        self::assertNull($result['totals']['commissionAverageRub']);
        self::assertNull($result['totals']['cacRub']);
    }

    public function testWbAndOzonClassificationAndTotalsBeforeLimit(): void
    {
        $this->stubSales([
            new ListingSalesAggregateDTO('wb-1', 'WB Товар', 'WB-SKU', 'wildberries', '1000.00', 3, '200.00', 3),
            new ListingSalesAggregateDTO('oz-1', 'Ozon Товар', 'OZ-SKU', 'ozon', '400.00', 2, '120.00', 2),
        ]);

        $this->stubCosts([
            'wb-1' => [
                new ListingCostCategoryAggregateDTO('wb-1', 'commission', 'Комиссия WB', '100.00', '100.00', '0.00'),
                new ListingCostCategoryAggregateDTO('wb-1', 'logistics_delivery', 'Логистика доставка', '50.00', '50.00', '0.00'),
                new ListingCostCategoryAggregateDTO('wb-1', 'logistics_return', 'Логистика возврат', '20.00', '20.00', '0.00'),
                new ListingCostCategoryAggregateDTO('wb-1', 'warehouse_logistics', 'Логистика склада', '30.00', '30.00', '0.00'),
                new ListingCostCategoryAggregateDTO('wb-1', 'acquiring', 'Эквайринг', '10.00', '10.00', '0.00'),
                new ListingCostCategoryAggregateDTO('wb-1', 'wb_okazanie_uslug_wb_prodvizhenie', 'Продвижение WB', '15.00', '15.00', '0.00'),
                new ListingCostCategoryAggregateDTO('wb-1', 'penalty', 'Штраф', '5.00', '5.00', '0.00'),
            ],
            'oz-1' => [
                new ListingCostCategoryAggregateDTO('oz-1', 'ozon_sale_commission', 'Комиссия Ozon', '40.00', '40.00', '0.00'),
                new ListingCostCategoryAggregateDTO('oz-1', 'ozon_logistic_direct', 'Логистика Ozon', '12.00', '12.00', '0.00'),
            ],
        ]);

        $this->stubAdSpend([]);
        $this->stubTotalAdSpend('0');

        $result = $this->query->execute(self::COMPANY_ID, null, self::PERIOD_FROM, self::PERIOD_TO, 1);

        self::assertCount(1, $result['items'], 'limit applies to rows only');
        self::assertSame(140.0, $result['totals']['commission']);
        self::assertSame(112.0, $result['totals']['logistics']);
        self::assertSame(30.0, $result['totals']['otherCosts']);

        $fullResult = $this->query->execute(self::COMPANY_ID, null, self::PERIOD_FROM, self::PERIOD_TO);
        $wb = $this->findRow($fullResult['items'], 'wb-1');
        self::assertNotNull($wb);

        self::assertSame(100.0, $wb['commission']);
        self::assertSame(100.0, $wb['logistics']);
        self::assertSame(30.0, $wb['otherCosts']);

        $allGroups = array_column($wb['allCostsBreakdown'], 'serviceGroup');
        self::assertContains('Услуги партнёров', $allGroups);
        self::assertContains('Продвижение и реклама', $allGroups);
        self::assertContains('Другие услуги и штрафы', $allGroups);

        $partners = $this->findBreakdownGroup($wb['allCostsBreakdown'], 'Услуги партнёров');
        self::assertNotNull($partners);
        self::assertSame('acquiring', $partners['categories'][0]['code']);
        self::assertArrayNotHasKey('marketplace', $partners['categories'][0]);

        $promo = $this->findBreakdownGroup($wb['allCostsBreakdown'], 'Продвижение и реклама');
        self::assertNotNull($promo);

        $penalty = $this->findBreakdownGroup($wb['allCostsBreakdown'], 'Другие услуги и штрафы');
        self::assertNotNull($penalty);
    }

    public function testMarketplaceFilterIsPropagatedToBothAdsFacadeCalls(): void
    {
        $this->stubSales([]);
        $this->stubAdSpend([]);

        $marketplaceArg = 'ozon';
        $from = new \DateTimeImmutable(self::PERIOD_FROM);
        $to = new \DateTimeImmutable(self::PERIOD_TO);

        $this->query->execute(self::COMPANY_ID, $marketplaceArg, self::PERIOD_FROM, self::PERIOD_TO);

        self::assertNotNull($this->lastAdSpendCall);
        self::assertSame(self::COMPANY_ID, $this->lastAdSpendCall[0]);
        self::assertEquals($from, $this->lastAdSpendCall[1]);
        self::assertEquals($to, $this->lastAdSpendCall[2]);
        self::assertSame($marketplaceArg, $this->lastAdSpendCall[3]);

        self::assertNotNull($this->lastTotalAdSpendCall);
        self::assertSame(self::COMPANY_ID, $this->lastTotalAdSpendCall[0]);
        self::assertEquals($from, $this->lastTotalAdSpendCall[1]);
        self::assertEquals($to, $this->lastTotalAdSpendCall[2]);
        self::assertSame($marketplaceArg, $this->lastTotalAdSpendCall[3]);
    }

    public function testStockQtyAndCapitalCalculatedFromInventoryFacade(): void
    {
        $this->stubSales([
            new ListingSalesAggregateDTO('l-stock', 'Товар', 'SKU-ST', 'ozon', '1000.00', 5, '300.00', 5),
        ]);
        $this->stubAdSpend([]);
        $this->stubTotalAdSpend('0');
        $this->stubStockQty(['l-stock' => 12.5]);

        $result = $this->execute();
        $row = $this->findRow($result['items'], 'l-stock');
        self::assertNotNull($row);
        self::assertSame(12.5, $row['stockQty']);
        self::assertSame(750.0, $row['stockCapitalRub']);
    }

    public function testStockCapitalIsUnknownWhenUnitCostIsUnknown(): void
    {
        $this->stubSales([
            new ListingSalesAggregateDTO('l-zero', 'Товар', 'SKU-0', 'ozon', '100.00', 1, '0.00', 0),
        ]);
        $this->stubAdSpend([]);
        $this->stubTotalAdSpend('0');
        $this->stubStockQty(['l-zero' => 7.0]);
        $this->stubTags(['l-zero' => ['t-zero']]);

        $result = $this->execute(withTagSummary: true);
        $row = $this->findRow($result['items'], 'l-zero');
        $summary = $this->findTagSummaryRow($result['tagSummary'], 't-zero');
        self::assertNotNull($row);
        self::assertNotNull($summary);
        // costPriceQuantity = 0 означает «себестоимость единицы неизвестна», а не «равна
        // нулю»: неизвестна и она сама, и денежная оценка остатка.
        self::assertNull($row['costPriceUnit']);
        // Остаток именно известен — иначе тест доказывал бы другую ветку.
        self::assertSame(7.0, $row['stockQty']);
        self::assertNull($row['stockCapitalRub']);
        self::assertNull($summary['stockCapitalRub']);
        self::assertSame(1, $summary['stockCapitalUnknownCount']);
    }

    public function testTagSummarySumsOnlyKnownStockCapitalInMixedGroup(): void
    {
        // Смешанная группа: у одного листинга капитал известен, у другого нет.
        // Сумма обязана содержать только известное значение и честно сообщать,
        // сколько листингов в неё не вошло.
        $this->stubSales([
            new ListingSalesAggregateDTO('l-known', 'Известный', 'SKU-K', 'ozon', '200.00', 2, '100.00', 2),
            new ListingSalesAggregateDTO('l-unknown', 'Без себестоимости', 'SKU-U', 'ozon', '100.00', 1, '0.00', 0),
        ]);
        $this->stubAdSpend([]);
        $this->stubTotalAdSpend('0');
        $this->stubStockQty(['l-known' => 3.0, 'l-unknown' => 5.0]);
        $this->stubTags(['l-known' => ['t-mix'], 'l-unknown' => ['t-mix']]);

        $result = $this->execute(withTagSummary: true);
        $summary = $this->findTagSummaryRow($result['tagSummary'], 't-mix');

        self::assertNotNull($summary);
        // l-known: costPriceUnit = 100/2 = 50, капитал = 3 * 50 = 150.
        // l-unknown в сумму не входит.
        self::assertSame(150.0, $summary['stockCapitalRub']);
        self::assertSame(1, $summary['stockCapitalUnknownCount']);
        self::assertSame(2, $summary['listingsCount']);
    }

    public function testResponseCarriesStockProvenance(): void
    {
        // Прочерк в колонке остатка сам по себе не объясняет, почему значения нет.
        // Дата снапшота и список отброшенных источников делают это различимым.
        $this->stubSales([
            new ListingSalesAggregateDTO('l-1', 'Товар', 'SKU-1', 'ozon', '100.00', 1, '10.00', 1),
        ]);
        $this->stubAdSpend([]);
        $this->stubTotalAdSpend('0');
        $this->stubStockQty(['l-1' => 3.0]);
        $this->stubStaleStockSources(['wildberries' => '2026-05-23']);

        $result = $this->execute();

        self::assertSame(['ozon' => '2026-04-30'], $result['stock']['snapshotDateBySource']);
        self::assertSame(['wildberries' => '2026-05-23'], $result['stock']['staleSources']);
    }

    public function testStockCapitalIsZeroWhenUnitCostIsGenuinelyZero(): void
    {
        // Отличие от предыдущего теста: продажи есть (costPriceQuantity = 2), но
        // себестоимость нулевая. Это известный ноль, и он должен остаться нулём.
        $this->stubSales([
            new ListingSalesAggregateDTO('l-free', 'Товар', 'SKU-FREE', 'ozon', '100.00', 2, '0.00', 2),
        ]);
        $this->stubAdSpend([]);
        $this->stubTotalAdSpend('0');
        $this->stubStockQty(['l-free' => 7.0]);
        $this->stubTags(['l-free' => ['t-free']]);

        $result = $this->execute(withTagSummary: true);
        $row = $this->findRow($result['items'], 'l-free');
        $summary = $this->findTagSummaryRow($result['tagSummary'], 't-free');

        self::assertNotNull($row);
        self::assertNotNull($summary);
        // Продажи есть (costPriceQuantity = 2), себестоимость нулевая — это известный
        // ноль, и он обязан остаться нулём, а не превратиться в «неизвестно».
        self::assertSame(0.0, $row['costPriceUnit']);
        self::assertSame(7.0, $row['stockQty']);
        self::assertSame(0.0, $row['stockCapitalRub']);
        self::assertSame(0.0, $summary['stockCapitalRub']);
        self::assertSame(0, $summary['stockCapitalUnknownCount']);
    }

    public function testStockCapitalUsesCostHistoryWhenNoSoldUnitHasCost(): void
    {
        // Регрессия 26.10.2026 (К43): остаток 775 шт., продаж в периоде нет — капитал
        // был «—», хотя себестоимость листинга задана в истории цен.
        $this->stubSales([
            new ListingSalesAggregateDTO('l-sold', 'Проданный', 'SKU-SOLD', 'ozon', '1000.00', 5, '300.00', 5),
            new ListingSalesAggregateDTO('l-no-cost', 'Без себестоимости в продажах', 'SKU-NC', 'ozon', '100.00', 1, '0.00', 0),
        ]);
        $this->stubAdSpend([]);
        $this->stubTotalAdSpend('0');
        $this->stubStockQty(['l-sold' => 2.0, 'l-no-cost' => 4.0, 'l-dead-stock' => 775.0]);
        $this->stubMeta([
            new ListingMetaDTO('l-dead-stock', 'Грязь в баллончике', 'SKU-K43', 'ozon', 'К43'),
        ]);
        $this->historyCostByListing = ['l-sold' => '999.00', 'l-no-cost' => '80.00', 'l-dead-stock' => '201.00'];
        $this->stubTags(['l-sold' => ['t'], 'l-no-cost' => ['t'], 'l-dead-stock' => ['t']]);

        $result = $this->execute(withTagSummary: true);
        $deadStock = $this->findRow($result['items'], 'l-dead-stock');
        $noCost = $this->findRow($result['items'], 'l-no-cost');
        $sold = $this->findRow($result['items'], 'l-sold');
        $summary = $this->findTagSummaryRow($result['tagSummary'], 't');

        self::assertNotNull($deadStock);
        self::assertNotNull($noCost);
        self::assertNotNull($sold);
        self::assertNotNull($summary);
        self::assertSame(155775.0, $deadStock['stockCapitalRub']);
        self::assertSame(320.0, $noCost['stockCapitalRub']);
        // Себестоимость единицы проданного не подменяется историей: продаж с ценой не было.
        self::assertNull($deadStock['costPriceUnit']);
        self::assertNull($noCost['costPriceUnit']);
        // Известная по продажам себестоимость (300 / 5 = 60) главнее истории.
        self::assertSame(120.0, $sold['stockCapitalRub']);
        self::assertSame(156215.0, $summary['stockCapitalRub']);
        self::assertSame(0, $summary['stockCapitalUnknownCount']);

        // История запрашивается одним вызовом, только для листингов без цены из продаж,
        // на последний день периода.
        self::assertNotNull($this->lastHistoryCostCall);
        [$requestedIds, $date] = $this->lastHistoryCostCall;
        sort($requestedIds);
        self::assertSame(['l-dead-stock', 'l-no-cost'], $requestedIds);
        self::assertSame(self::PERIOD_TO, $date->format('Y-m-d'));
    }

    public function testStockCapitalStaysUnknownWithoutCostHistory(): void
    {
        $this->stubSales([]);
        $this->stubAdSpend([]);
        $this->stubTotalAdSpend('0');
        $this->stubStockQty(['l-no-history' => 79.0]);
        $this->stubMeta([
            new ListingMetaDTO('l-no-history', 'Без истории цен', 'SKU-NH', 'ozon'),
        ]);

        $row = $this->findRow($this->execute()['items'], 'l-no-history');

        self::assertNotNull($row);
        self::assertSame(79.0, $row['stockQty']);
        self::assertNull($row['stockCapitalRub']);
    }

    public function testEmptyEverythingProducesZeroTotals(): void
    {
        $this->stubSales([]);
        $this->stubAdSpend([]);
        $this->stubTotalAdSpend('0');

        $result = $this->execute();

        self::assertSame([], $result['items']);
        self::assertSame(0.0, $result['totals']['revenue']);
        self::assertSame(0.0, $result['totals']['adSpend']);
        self::assertSame(0.0, $result['totals']['totalCosts']);
        self::assertSame(0.0, $result['totals']['profit']);
        self::assertNull($result['totals']['drrPercent']);
        self::assertNull($result['totals']['marginPercent']);
        self::assertNull($result['totals']['roiPercent']);
    }

    public function testListingWithStockAndNoMovementProducesRow(): void
    {
        // Залежавшийся товар: остаток есть, за период ни продаж, ни возвратов, ни затрат.
        // До этого изменения такая позиция в отчёт не попадала вовсе.
        $this->stubSales([]);
        $this->stubReturns([]);
        $this->stubCosts([]);
        $this->stubAdSpend([]);
        $this->stubTotalAdSpend('0');
        $this->stubStockQty(['l-dead-stock' => 17.0]);
        $this->stubMeta([
            new ListingMetaDTO('l-dead-stock', 'Залежавшийся товар', 'SKU-DEAD', 'ozon', 'ART-DEAD'),
        ]);

        $result = $this->execute();
        $row = $this->findRow($result['items'], 'l-dead-stock');

        self::assertNotNull($row, 'Листинг с остатком обязан давать строку даже без движения за период.');
        self::assertSame(17.0, $row['stockQty']);
        self::assertSame('Залежавшийся товар', $row['title']);
        self::assertSame('SKU-DEAD', $row['sku']);
        self::assertSame('ozon', $row['marketplace']);
        self::assertSame(0.0, $row['revenue']);
        self::assertSame(0, $row['quantity']);
    }

    public function testListingWithZeroStockAndNoMovementProducesNoRow(): void
    {
        // Строка «остаток 0, движения нет» ничего не сообщает — это чистый шум.
        $this->stubSales([]);
        $this->stubReturns([]);
        $this->stubCosts([]);
        $this->stubAdSpend([]);
        $this->stubTotalAdSpend('0');
        $this->stubStockQty(['l-zero-stock' => 0.0]);
        $this->stubMeta([
            new ListingMetaDTO('l-zero-stock', 'Нулевой остаток', 'SKU-ZERO', 'ozon'),
        ]);

        $result = $this->execute();

        self::assertNull($this->findRow($result['items'], 'l-zero-stock'));
        self::assertSame([], $result['items']);
    }

    public function testStockOnlyRowsDoNotChangeMovementTotals(): void
    {
        $this->stubSales([
            new ListingSalesAggregateDTO('l-sold', 'Проданный', 'SKU-SOLD', 'ozon', '1000.00', 5, '300.00', 5),
        ]);
        $this->stubReturns([]);
        $this->stubCosts([]);
        $this->stubAdSpend([]);
        $this->stubTotalAdSpend('0');
        $this->stubStockQty(['l-sold' => 2.0, 'l-dead-stock' => 17.0]);
        $this->stubMeta([
            new ListingMetaDTO('l-dead-stock', 'Залежавшийся товар', 'SKU-DEAD', 'ozon'),
        ]);

        $result = $this->execute();

        self::assertCount(2, $result['items'], 'Обе позиции должны присутствовать.');
        self::assertSame(1000.0, $result['totals']['revenue']);
        self::assertSame(5, $result['totals']['quantity']);
        self::assertSame(0.0, $result['totals']['returnsTotal']);
        self::assertSame(0, $result['totals']['returnsQuantity']);
        self::assertSame(300.0, $result['totals']['costPriceTotal']);
    }

    public function testStockOnlyListingIsSubjectToTagFilter(): void
    {
        $this->stubSales([]);
        $this->stubReturns([]);
        $this->stubCosts([]);
        $this->stubAdSpend([]);
        $this->stubTotalAdSpend('0');
        $this->stubStockQty(['l-tagged' => 3.0, 'l-untagged' => 4.0]);
        $this->stubMeta([
            new ListingMetaDTO('l-tagged', 'С тегом', 'SKU-T', 'ozon'),
            new ListingMetaDTO('l-untagged', 'Без тега', 'SKU-U', 'ozon'),
        ]);
        $this->tagsByListing = ['l-tagged' => ['tag-1']];

        $result = $this->execute(tagIds: ['tag-1']);

        self::assertNotNull($this->findRow($result['items'], 'l-tagged'));
        self::assertNull($this->findRow($result['items'], 'l-untagged'));
    }

    public function testMarketplaceFilterIsForwardedToInventoryFacade(): void
    {
        // Остатки хранятся по всем источникам компании. Без проброса фильтра
        // отчёт по Ozon получил бы строки листингов Wildberries.
        $this->stubSales([]);
        $this->stubAdSpend([]);
        $this->stubTotalAdSpend('0');
        $this->stubStockQty([]);

        $this->execute();

        self::assertNotNull($this->lastStockCall);
        self::assertSame(self::COMPANY_ID, $this->lastStockCall[0]);
        self::assertSame(self::PERIOD_TO, $this->lastStockCall[1]->format('Y-m-d'));
        self::assertSame('ozon', $this->lastStockCall[2]);
    }

    /**
     * @param list<ListingSalesAggregateDTO> $sales
     */
    private function stubSales(array $sales): void
    {
        $keyed = [];
        foreach ($sales as $s) {
            $keyed[$s->listingId] = $s;
        }
        $this->salesAggregates = $keyed;
    }

    /**
     * @param array<string, list<ListingCostCategoryAggregateDTO>> $costs
     */
    private function stubCosts(array $costs): void
    {
        $this->costAggregates = $costs;
    }

    /**
     * @param list<ListingReturnAggregateDTO> $returns
     */
    private function stubReturns(array $returns): void
    {
        $keyed = [];
        foreach ($returns as $ret) {
            $keyed[$ret->listingId] = $ret;
        }
        $this->returnAggregates = $keyed;
    }

    /**
     * @param list<ListingMetaDTO> $meta
     */
    private function stubMeta(array $meta): void
    {
        $keyed = [];
        foreach ($meta as $m) {
            $keyed[$m->id] = $m;
        }
        $this->listingMeta = $keyed;
    }

    /**
     * @param array<string, float> $stockQtyByListing
     */
    private function stubStockQty(array $stockQtyByListing): void
    {
        $this->stockQtyByListing = $stockQtyByListing;
    }

    /**
     * @param array<string, string> $staleSources
     */
    private function stubStaleStockSources(array $staleSources): void
    {
        $this->staleStockSources = $staleSources;
    }

    /**
     * @param array<string, string> $byListing
     */
    private function stubAdSpend(array $byListing): void
    {
        $this->adSpendByListing = $byListing;
    }

    private function stubTotalAdSpend(string $value): void
    {
        $this->totalAdSpend = $value;
    }

    /**
     * @param list<array<string, mixed>> $groups
     *
     * @return array<string, mixed>|null
     */
    private function findBreakdownGroup(array $groups, string $serviceGroup): ?array
    {
        foreach ($groups as $group) {
            if (($group['serviceGroup'] ?? null) === $serviceGroup) {
                return $group;
            }
        }

        return null;
    }

    /**
     * @param list<string> $tagIds
     *
     * @return array{items: list<array<string, mixed>>, totals: array<string, mixed>, unallocated: array<string, mixed>|null, tagSummary: list<array<string, mixed>>, stock: array{snapshotDateBySource: array<string, string>, staleSources: array<string, string>}}
     */
    private function execute(array $tagIds = [], bool $tagsMatchAll = false, bool $withTagSummary = false, ?string $search = null): array
    {
        return $this->query->execute(
            self::COMPANY_ID,
            'ozon',
            self::PERIOD_FROM,
            self::PERIOD_TO,
            search: $search,
            tagIds: $tagIds,
            tagsMatchAll: $tagsMatchAll,
            withTagSummary: $withTagSummary,
        );
    }

    /**
     * @param list<array<string, mixed>> $summary
     *
     * @return array<string, mixed>|null
     */
    private function findTagSummaryRow(array $summary, ?string $tagId): ?array
    {
        foreach ($summary as $row) {
            if (($row['tagId'] ?? null) === $tagId) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @param array<string, list<string>> $tagsByListing listingId => tagIds
     */
    private function stubTags(array $tagsByListing): void
    {
        $this->tagsByListing = $tagsByListing;
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return array<string, mixed>|null
     */
    private function findRow(array $items, string $listingId): ?array
    {
        foreach ($items as $item) {
            if ($item['listingId'] === $listingId) {
                return $item;
            }
        }

        return null;
    }
}

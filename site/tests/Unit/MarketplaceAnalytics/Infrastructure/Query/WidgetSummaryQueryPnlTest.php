<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketplaceAnalytics\Infrastructure\Query;

use App\Company\Facade\CompanyTaxProfileFacadeInterface;
use App\Company\Facade\VatRatesByMonth;
use App\Marketplace\DTO\ListingReturnAggregateDTO;
use App\Marketplace\DTO\ListingSalesAggregateDTO;
use App\Marketplace\Facade\CostCategoryCatalogFacade;
use App\Marketplace\Facade\MarketplaceFacade;
use App\MarketplaceAds\Facade\MarketplaceAdsFacade;
use App\MarketplaceAnalytics\Application\Service\MarketplaceCostAnalyticsGroupResolver;
use App\MarketplaceAnalytics\Application\Service\OzonOrderAdCoverage;
use App\MarketplaceAnalytics\Infrastructure\Query\OzonOrderAdAccrualQuery;
use App\MarketplaceAnalytics\Infrastructure\Query\WidgetSummaryQuery;
use App\MarketplaceEconomics\Application\DTO\DirectSelfBuyout;
use App\MarketplaceEconomics\Facade\MarketplaceEconomicsFacadeInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class WidgetSummaryQueryPnlTest extends TestCase
{
    use \App\Tests\Support\Mock\MocksFinalClasses;

    private const COMPANY_ID = '11111111-1111-1111-1111-111111111111';

    private MarketplaceFacade $facade;
    private MockObject $adsFacade;
    private Connection $connection;
    private MarketplaceCostAnalyticsGroupResolver $groupResolver;
    private WidgetSummaryQuery $query;

    private MarketplaceEconomicsFacadeInterface&MockObject $economics;

    protected function setUp(): void
    {
        $this->facade = $this->createMock(MarketplaceFacade::class);
        $this->adsFacade = $this->mockObject(MarketplaceAdsFacade::class);
        $this->connection = $this->createMock(Connection::class);
        $this->groupResolver = new MarketplaceCostAnalyticsGroupResolver(new CostCategoryCatalogFacade());
        $adsFacade = $this->asAdsFacade($this->adsFacade);
        $this->economics = $this->createMock(MarketplaceEconomicsFacadeInterface::class);
        $this->query = new WidgetSummaryQuery(
            $this->facade,
            $adsFacade,
            $this->connection,
            $this->groupResolver,
            new OzonOrderAdAccrualQuery($this->connection),
            new OzonOrderAdCoverage($adsFacade),
            new VatRatesByMonth($this->createStub(CompanyTaxProfileFacadeInterface::class)),
            $this->economics,
        );
    }

    public function testAllSalesBoughtOutHaveNoDrr(): void
    {
        $this->stubSales([
            new ListingSalesAggregateDTO('l1', 'A', '1', 'ozon', '1000.10', 1, '0', 0),
            new ListingSalesAggregateDTO('l2', 'B', '2', 'ozon', '1000.20', 1, '0', 0),
        ]);
        $this->stubReturns([]);
        $this->stubCostRows([]);
        $prices = [];
        foreach (['l1' => 100010, 'l2' => 100020] as $id => $minor) {
            $prices[$id] = new \App\Marketplace\DTO\ListingRevenueWithSppDTO($id, (string) ($minor / 100), '0', 0, 0, [
                '2026-04-01' => ['qty' => 1, 'priced' => 0, 'cost' => 0, 'sales' => $minor, 'net' => $minor, 'rate' => 0, 'missing' => false],
            ]);
        }
        self::asInstanceOf($this->facade, MockObject::class)->method('getRevenueWithSppByListing')->willReturn($prices);
        $this->economics->method('directSelfBuyouts')->willReturn([
            'l1' => ['2026-04-01' => new DirectSelfBuyout(1, 100010, 100010, 0, 0, 0, 0, 0, 100, 0, 100)],
            'l2' => ['2026-04-01' => new DirectSelfBuyout(1, 100020, 100020, 0, 0, 0, 0, 0, 100, 0, 100)],
        ]);
        $row = $this->query->getSummary(self::COMPANY_ID, 'ozon', new \DateTimeImmutable('2026-04-01'), new \DateTimeImmutable('2026-04-30'), selfBuyouts: true);
        self::assertSame(2, $row['buyoutQty'] ?? null);
        self::assertArrayHasKey('promotionDrr', $row);
        self::assertNull($row['promotionDrr']);
    }

    public function testDirectBuyoutsAreChargedOnce(): void
    {
        $this->stubSales([new ListingSalesAggregateDTO('l1', 'Товар', 'SKU', 'ozon', '2000.00', 2, '600.00', 2)]);
        self::asInstanceOf($this->facade, MockObject::class)->method('getRevenueWithSppByListing')->willReturn([
            'l1' => new \App\Marketplace\DTO\ListingRevenueWithSppDTO('l1', '2000.00', '0', 0, 0, [
                '2026-04-01' => ['qty' => 2, 'priced' => 2, 'cost' => 60000, 'sales' => 200000, 'net' => 200000, 'rate' => 0, 'missing' => false],
            ]),
        ]);
        $this->economics->expects(self::once())->method('directSelfBuyouts')->willReturn([
            'l1' => ['2026-04-01' => new DirectSelfBuyout(1, 100000, 100000, 0, 30000, 15000, 0, 0, 5000, 0, 20000)],
        ]);
        $this->stubReturns([]);
        $this->stubCostRows([
            ['marketplace' => 'ozon', 'category_code' => 'ozon_sale_commission', 'category_name' => 'Комиссия', 'costs_amount' => '-300.00', 'storno_amount' => '0.00', 'net_amount' => '-300.00'],
        ]);
        $row = $this->query->getSummary(self::COMPANY_ID, 'ozon', new \DateTimeImmutable('2026-04-01'), new \DateTimeImmutable('2026-04-30'), selfBuyouts: true);
        self::assertSame([1000.0, -300.0, -350.0, 350.0], [$row['revenue'], $row['costPriceTotal'], $row['totalCosts'], $row['profit']]);
        self::assertSame([1, 50.0, 200.0, 20.0], [$row['buyoutQty'] ?? null, $row['buyoutShare'] ?? null, $row['buyoutExpense'] ?? null, $row['promotionDrr'] ?? null]);
    }

    public function testReturnsNegativeReturnsTotal(): void
    {
        $this->stubSales([
            new ListingSalesAggregateDTO('l1', 'Product', 'SKU1', 'ozon', '1000.00', 5, '0.00', 0),
        ]);
        $this->stubReturns([
            new ListingReturnAggregateDTO('l1', '200.00', 2),
        ]);
        $this->stubCostRows([]);

        $result = $this->executeSummary();

        self::assertSame(1000.0, $result['revenue']);
        self::assertSame(-200.0, $result['returnsTotal']);
    }

    public function testReturnsNegativeCostPriceTotal(): void
    {
        $this->stubSales([
            new ListingSalesAggregateDTO('l1', 'Product', 'SKU1', 'ozon', '5000.00', 10, '800.00', 10),
        ]);
        $this->stubReturns([]);
        $this->stubCostRows([]);

        $result = $this->executeSummary();

        self::assertSame(5000.0, $result['revenue']);
        self::assertSame(-800.0, $result['costPriceTotal']);
    }

    public function testCostGroupNetAmountIsNegative(): void
    {
        $this->stubSales([]);
        $this->stubReturns([]);
        $this->stubCostRows([
            ['marketplace' => 'ozon', 'category_code' => 'ozon_sale_commission', 'category_name' => 'Комиссия', 'costs_amount' => '-500.00', 'storno_amount' => '0.00', 'net_amount' => '-500.00'],
        ]);

        $result = $this->executeSummary();

        $group = $this->findGroup($result['widgetGroups'], 'Комиссия');
        self::assertNotNull($group);
        self::assertSame(-500.0, $group['netAmount']);
        self::assertSame(-500.0, $group['costsAmount']);
        self::assertSame(0.0, $group['stornoAmount']);
    }

    public function testStornoIsPositiveInPnl(): void
    {
        $this->stubSales([]);
        $this->stubReturns([]);
        $this->stubCostRows([
            ['marketplace' => 'ozon', 'category_code' => 'ozon_sale_commission', 'category_name' => 'Комиссия', 'costs_amount' => '-1000.00', 'storno_amount' => '300.00', 'net_amount' => '-700.00'],
        ]);

        $result = $this->executeSummary();

        $group = $this->findGroup($result['widgetGroups'], 'Комиссия');
        self::assertNotNull($group);
        self::assertSame(-700.0, $group['netAmount']);
        self::assertSame(300.0, $group['stornoAmount']);
    }

    public function testProfitFormulaAddition(): void
    {
        $this->stubSales([
            new ListingSalesAggregateDTO('l1', 'Товар', 'SKU1', 'ozon', '5000.00', 10, '1000.00', 10),
        ]);
        $this->stubReturns([
            new ListingReturnAggregateDTO('l1', '200.00', 1),
        ]);
        $this->stubCostRows([
            ['marketplace' => 'ozon', 'category_code' => 'ozon_sale_commission', 'category_name' => 'Комиссия', 'costs_amount' => '-800.00', 'storno_amount' => '0.00', 'net_amount' => '-800.00'],
            ['marketplace' => 'ozon', 'category_code' => 'ozon_logistic_direct', 'category_name' => 'FBO', 'costs_amount' => '-500.00', 'storno_amount' => '100.00', 'net_amount' => '-400.00'],
        ]);

        $result = $this->executeSummary();

        // revenue=5000, returnsTotal=-200, costPriceTotal=-1000, totalCosts=-1200
        // profit = 5000 + (-200) + (-1000) + (-1200) = 2600
        self::assertSame(5000.0, $result['revenue']);
        self::assertSame(-200.0, $result['returnsTotal']);
        self::assertSame(-1000.0, $result['costPriceTotal']);
        self::assertSame(-1200.0, $result['totalCosts']);
        self::assertSame(2600.0, $result['profit']);
    }

    public function testReturnedUnitsGiveBackTheirCostPrice(): void
    {
        // Регрессия 23.11: карточки = «Итого» отчёта, себестоимость возврата вычитается из себестоимости.
        $this->stubSales([
            new ListingSalesAggregateDTO('l1', 'Товар', 'SKU1', 'ozon', '5000.00', 10, '1000.00', 10),
        ]);
        $this->stubReturns([
            new ListingReturnAggregateDTO('l1', '200.00', 1, '100.00'),
        ]);
        $this->stubCostRows([]);

        $result = $this->executeSummary();

        self::assertSame(-900.0, $result['costPriceTotal']);
        // profit = 5000 − 200 − 900 = 3900
        self::assertSame(3900.0, $result['profit']);
    }

    public function testMarginPercentCalculation(): void
    {
        $this->stubSales([
            new ListingSalesAggregateDTO('l1', 'T', 'S', 'ozon', '10000.00', 10, '2000.00', 10),
        ]);
        $this->stubReturns([]);
        $this->stubCostRows([
            ['marketplace' => 'ozon', 'category_code' => 'ozon_sale_commission', 'category_name' => 'K', 'costs_amount' => '-3000.00', 'storno_amount' => '0.00', 'net_amount' => '-3000.00'],
        ]);

        $result = $this->executeSummary();

        // profit = 10000 + 0 + (-2000) + (-3000) = 5000
        // margin = 5000 / 10000 * 100 = 50.0
        self::assertSame(5000.0, $result['profit']);
        self::assertSame(50.0, $result['marginPercent']);
    }

    public function testEmptyDataReturnsZeros(): void
    {
        $this->stubSales([]);
        $this->stubReturns([]);
        $this->stubCostRows([]);

        $result = $this->executeSummary();

        self::assertSame(0.0, $result['revenue']);
        self::assertSame(0.0, $result['returnsTotal']);
        self::assertSame(0.0, $result['costPriceTotal']);
        self::assertSame(0.0, $result['totalCosts']);
        self::assertSame(0.0, $result['profit']);
        self::assertNull($result['marginPercent']);
    }

    public function testWidgetGroupsSortedByNetAmountAscending(): void
    {
        $this->stubSales([]);
        $this->stubReturns([]);
        $this->stubCostRows([
            ['marketplace' => 'ozon', 'category_code' => 'ozon_sale_commission', 'category_name' => 'Комиссия', 'costs_amount' => '-300.00', 'storno_amount' => '0.00', 'net_amount' => '-300.00'],
            ['marketplace' => 'ozon', 'category_code' => 'ozon_logistic_direct', 'category_name' => 'FBO', 'costs_amount' => '-700.00', 'storno_amount' => '0.00', 'net_amount' => '-700.00'],
            ['marketplace' => 'ozon', 'category_code' => 'ozon_cpc', 'category_name' => 'Реклама', 'costs_amount' => '-100.00', 'storno_amount' => '0.00', 'net_amount' => '-100.00'],
        ]);

        $result = $this->executeSummary();

        $groupNames = array_map(
            static fn (array $g): string => $g['serviceGroup'],
            array_filter($result['widgetGroups'], static fn (array $g): bool => 0.0 !== $g['netAmount']),
        );
        $groupNames = array_values($groupNames);

        self::assertSame(['Логистика', 'Комиссия'], $groupNames, 'ozon_cpc — не группа затрат, реклама из статистики');
    }

    public function testCompensationStornoBecomesPositiveNet(): void
    {
        $this->stubSales([]);
        $this->stubReturns([]);
        $this->stubCostRows([
            ['marketplace' => 'ozon', 'category_code' => 'ozon_compensation', 'category_name' => 'Компенсация', 'costs_amount' => '0.00', 'storno_amount' => '1799.00', 'net_amount' => '1799.00'],
        ]);

        $result = $this->executeSummary();

        $group = $this->findGroup($result['widgetGroups'], 'Прочие');
        self::assertNotNull($group);
        self::assertSame(1799.0, $group['netAmount']);

        $cat = $group['categories'][0] ?? null;
        self::assertNotNull($cat);
        self::assertSame('ozon_compensation', $cat['code']);
        self::assertSame(1799.0, $cat['netAmount']);
    }

    /**
     * Компенсация, пришедшая как storno, показывается доходом.
     *
     * Раньше этот тест утверждал другое: что доходом показывается и компенсация
     * с operation_type = 'charge', потому что SQL спец-кейсил код категории. Тот
     * обход убран — направление берётся из operation_type, — и утверждение стало
     * неверным. Проверяется именно storno-строка, какую отдаёт SQL.
     */
    public function testCompensationStornoShownAsIncome(): void
    {
        $this->stubSales([]);
        $this->stubReturns([]);
        $this->stubCostRows([
            ['marketplace' => 'ozon', 'category_code' => 'ozon_compensation', 'category_name' => 'Компенсации и декомпенсации Ozon', 'costs_amount' => '0.00', 'storno_amount' => '5480.00', 'net_amount' => '5480.00'],
        ]);

        $result = $this->executeSummary();

        $group = $this->findGroup($result['widgetGroups'], 'Прочие');
        self::assertNotNull($group);
        self::assertSame(5480.0, $group['netAmount']);

        $cat = $group['categories'][0] ?? null;
        self::assertNotNull($cat);
        self::assertSame('ozon_compensation', $cat['code']);
        self::assertSame(5480.0, $cat['netAmount']);
    }

    /**
     * Декомпенсация приходит как charge и показывается расходом (−ABS).
     */
    public function testDecompensationShownAsExpense(): void
    {
        $this->stubSales([]);
        $this->stubReturns([]);
        $this->stubCostRows([
            ['marketplace' => 'ozon', 'category_code' => 'ozon_decompensation', 'category_name' => 'Декомпенсация Ozon', 'costs_amount' => '-1274.00', 'storno_amount' => '0.00', 'net_amount' => '-1274.00'],
        ]);

        $result = $this->executeSummary();

        $group = $this->findGroup($result['widgetGroups'], 'Прочие');
        self::assertNotNull($group);
        self::assertSame(-1274.0, $group['netAmount']);

        $cat = $group['categories'][0] ?? null;
        self::assertNotNull($cat);
        self::assertSame('ozon_decompensation', $cat['code']);
        self::assertSame(-1274.0, $cat['netAmount']);
    }

    /**
     * Подгруппа компенсации+декомпенсации (ИП Сухоносов, февраль 2026):
     *   compensation  +5480  +  decompensation  −1274  =  +4206
     * После фикса — корректная сумма по группе «Другие услуги и штрафы».
     */
    public function testCompensationPlusDecompensationNetsToFourThousand(): void
    {
        $this->stubSales([]);
        $this->stubReturns([]);
        $this->stubCostRows([
            ['marketplace' => 'ozon', 'category_code' => 'ozon_compensation', 'category_name' => 'Компенсации и декомпенсации Ozon', 'costs_amount' => '0.00', 'storno_amount' => '5480.00', 'net_amount' => '5480.00'],
            ['marketplace' => 'ozon', 'category_code' => 'ozon_decompensation', 'category_name' => 'Декомпенсация Ozon', 'costs_amount' => '-1274.00', 'storno_amount' => '0.00', 'net_amount' => '-1274.00'],
        ]);

        $result = $this->executeSummary();

        $group = $this->findGroup($result['widgetGroups'], 'Прочие');
        self::assertNotNull($group);
        self::assertSame(4206.0, $group['netAmount']);
    }

    /**
     * Направление берётся из operation_type у всех строк без исключений.
     *
     * Раньше здесь стоял обход по коду категории — заплатка под исторические
     * данные, где бэкфилл сохранил положительные компенсации как charge. Дыры
     * больше нет: на 11.09.2026 ни одной строки, где обход менял бы исход. А
     * новым данным он навредил бы: разбор by-day пишет знак по каждой записи, и
     * настоящее списание показалось бы доходом.
     */
    public function testSqlTakesDirectionFromOperationTypeOnly(): void
    {
        $this->stubSales([]);
        $this->stubReturns([]);

        $capturedSql = null;
        $this->stubCostQuery(static function (string $sql) use (&$capturedSql): array {
            $capturedSql = $sql;

            return [];
        });

        $this->executeSummary();

        self::assertNotNull($capturedSql);
        self::assertStringNotContainsString("cc.code = 'ozon_compensation'", $capturedSql);
        self::assertStringNotContainsString("cc.code = 'ozon_decompensation'", $capturedSql);
        self::assertStringContainsString('c.operation_type AS effective_op', $capturedSql);
        self::assertStringContainsString('c.marketplace AS marketplace', $capturedSql);
        self::assertStringContainsString('GROUP BY marketplace, category_code, category_name', $capturedSql);
    }

    public function testWbCategoriesAreGroupedByWbMapping(): void
    {
        $this->stubSales([]);
        $this->stubReturns([]);
        $this->stubCostRows([
            ['marketplace' => 'wildberries', 'category_code' => 'commission', 'category_name' => 'Комиссия', 'costs_amount' => '-100.00', 'storno_amount' => '0.00', 'net_amount' => '-100.00'],
            ['marketplace' => 'wildberries', 'category_code' => 'logistics_delivery', 'category_name' => 'Логистика', 'costs_amount' => '-200.00', 'storno_amount' => '0.00', 'net_amount' => '-200.00'],
            ['marketplace' => 'wildberries', 'category_code' => 'acquiring', 'category_name' => 'Эквайринг', 'costs_amount' => '-300.00', 'storno_amount' => '0.00', 'net_amount' => '-300.00'],
            ['marketplace' => 'wildberries', 'category_code' => 'wb_okazanie_uslug_wb_prodvizhenie', 'category_name' => 'Продвижение', 'costs_amount' => '-400.00', 'storno_amount' => '0.00', 'net_amount' => '-400.00'],
            ['marketplace' => 'wildberries', 'category_code' => 'penalty', 'category_name' => 'Штраф', 'costs_amount' => '-500.00', 'storno_amount' => '0.00', 'net_amount' => '-500.00'],
        ]);

        $result = $this->executeSummaryFor('wildberries');

        // Группы — колонки таблицы (resolveUnitBucket); «Продвижение» WB — справка adAccrued.
        self::assertSame('commission', $this->findCategory($result['widgetGroups'], 'Комиссия')['code']);
        self::assertSame('logistics_delivery', $this->findCategory($result['widgetGroups'], 'Логистика')['code']);
        $otherCodes = array_column($this->findGroup($result['widgetGroups'], 'Прочие')['categories'] ?? [], 'code');
        sort($otherCodes);
        self::assertSame(['acquiring', 'penalty'], $otherCodes);
        self::assertSame(-400.0, $result['adAccrued']);
        self::assertSame(-1100.0, $result['totalCosts']);
    }

    public function testUnknownWbCodeFallsBackToOtherServicesAndPenalties(): void
    {
        $this->stubSales([]);
        $this->stubReturns([]);
        $this->stubCostRows([
            ['marketplace' => 'wildberries', 'category_code' => 'wb_unknown_code', 'category_name' => 'Неизвестно', 'costs_amount' => '-50.00', 'storno_amount' => '0.00', 'net_amount' => '-50.00'],
        ]);

        $result = $this->executeSummaryFor('wildberries');
        self::assertSame('wb_unknown_code', $this->findCategory($result['widgetGroups'], 'Прочие')['code']);
    }

    public function testMarketplaceNullDoesNotMergeCategoriesWithSameCode(): void
    {
        $this->stubSales([]);
        $this->stubReturns([]);
        $this->stubCostRows([
            ['marketplace' => 'ozon', 'category_code' => 'same_unknown_code', 'category_name' => 'Ozon unknown', 'costs_amount' => '-70.00', 'storno_amount' => '0.00', 'net_amount' => '-70.00'],
            ['marketplace' => 'wildberries', 'category_code' => 'same_unknown_code', 'category_name' => 'WB unknown', 'costs_amount' => '-30.00', 'storno_amount' => '0.00', 'net_amount' => '-30.00'],
        ]);

        $result = $this->executeSummaryFor(null);

        $group = $this->findGroup($result['widgetGroups'], 'Прочие');
        self::assertNotNull($group);
        self::assertCount(2, $group['categories']);
    }

    /**
     * Реклама — статистика за период, как totals.adSpend таблицы; учётные рекламные
     * категории (ozon_cpc, предоплата) в затраты не входят и отдаются справкой. Иначе
     * прибыль карточки расходилась с «Итого» на (учёт − статистика) — жалоба 08.11.2026.
     */
    public function testAdSpendFromStatisticsAndAccrualIsReference(): void
    {
        $this->stubSales([
            new ListingSalesAggregateDTO('l1', 'Товар', 'SKU1', 'ozon', '10000.00', 10, '2000.00', 10),
        ]);
        $this->stubReturns([]);
        $this->stubCostRows([
            ['marketplace' => 'ozon', 'category_code' => 'ozon_sale_commission', 'category_name' => 'Комиссия', 'costs_amount' => '-1000.00', 'storno_amount' => '0.00', 'net_amount' => '-1000.00'],
            ['marketplace' => 'ozon', 'category_code' => 'ozon_cpc', 'category_name' => 'Оплата за клик', 'costs_amount' => '-300.00', 'storno_amount' => '0.00', 'net_amount' => '-300.00'],
            ['marketplace' => 'ozon', 'category_code' => 'ozon_marketing_services', 'category_name' => 'Рекламные услуги', 'costs_amount' => '-5000.00', 'storno_amount' => '0.00', 'net_amount' => '-5000.00'],
        ]);
        $this->adsFacade->expects(self::once())->method('getTotalAdCostForPeriod')->willReturn('700.00');
        $this->adsFacade->expects(self::never())->method('getAdSpendByListingForPeriod');

        $result = $this->executeSummary();

        self::assertSame(-700.0, $this->findGroup($result['widgetGroups'], 'Реклама')['netAmount'] ?? null);
        self::assertSame(-5300.0, $result['adAccrued']);
        self::assertSame(-1700.0, $result['totalCosts']);
        // 10000 − 2000 − 1000 − 700
        self::assertSame(6300.0, $result['profit']);
    }

    /**
     * Под тегами реклама — статистика по листингам набора, справки нет.
     */
    public function testAdSpendUnderListingScopeIsAttributedOnly(): void
    {
        $this->stubSales([]);
        $this->stubReturns([]);
        $this->stubCostRows([]);
        $this->adsFacade->expects(self::never())->method('getTotalAdCostForPeriod');
        $this->adsFacade->method('getAdSpendByListingForPeriod')->willReturn(['l1' => '120.50', 'l2' => '999.00']);

        $result = $this->executeSummaryScopedTo(['l1']);

        self::assertSame(-120.5, $this->findGroup($result['widgetGroups'], 'Реклама')['netAmount'] ?? null);
        self::assertSame(-120.5, $result['profit']);
        self::assertNull($result['adAccrued']);
    }

    /**
     * Скоуп листингов сужает продажи и возвраты. До фикса виджеты его не знали
     * и под фильтром по тегам показывали выручку по всей компании, расходясь
     * со строкой «Итого» таблицы на той же странице.
     */
    public function testListingScopeRestrictsSalesAndReturns(): void
    {
        $this->stubSales([
            new ListingSalesAggregateDTO('l1', 'В скоупе', 'SKU1', 'ozon', '1000.00', 5, '400.00', 5),
            new ListingSalesAggregateDTO('l2', 'Вне скоупа', 'SKU2', 'ozon', '9000.00', 9, '3000.00', 9),
        ]);
        $this->stubReturns([
            new ListingReturnAggregateDTO('l1', '100.00', 1),
            new ListingReturnAggregateDTO('l2', '700.00', 2),
        ]);
        $this->stubCostRows([]);

        $result = $this->executeSummaryScopedTo(['l1']);

        self::assertSame(1000.0, $result['revenue'], 'Выручка должна считаться только по листингам из скоупа');
        self::assertSame(-100.0, $result['returnsTotal']);
        self::assertSame(-400.0, $result['costPriceTotal']);
    }

    /**
     * Затраты в скоупе берутся только по его листингам. Строки с listing_id IS NULL
     * (CPC, хранение) к конкретному тегу не относятся и выпадают — то же решение,
     * что принято для totals.adSpend в UnitExtendedQuery.
     */
    public function testListingScopeRestrictsCostsBySqlFilter(): void
    {
        $this->stubSales([]);
        $this->stubReturns([]);

        [$sql, $params, $types] = $this->captureCostQuery(['l1', 'l2']);

        self::assertNotNull($sql);
        self::assertStringContainsString('c.listing_id IN (:listingIds)', $sql);
        self::assertSame(['l1', 'l2'], $params['listingIds'] ?? null);
        self::assertSame(ArrayParameterType::STRING, $types['listingIds'] ?? null);
    }

    /**
     * Без скоупа поведение прежнее: затраты не ограничены листингами, иначе из
     * виджетов пропали бы категории с listing_id IS NULL.
     */
    public function testWithoutListingScopeCostsAreNotRestricted(): void
    {
        $this->stubSales([]);
        $this->stubReturns([]);

        [$sql, $params] = $this->captureCostQuery(null);

        self::assertNotNull($sql);
        self::assertStringNotContainsString('c.listing_id IN', $sql);
        self::assertArrayNotHasKey('listingIds', $params);
    }

    /**
     * Пустой скоуп (тег не выбрал ни одного листинга) — нули, а не полная выручка.
     * И без похода в БД: `IN ()` Postgres не примет.
     */
    public function testEmptyListingScopeYieldsZerosWithoutQuery(): void
    {
        $this->stubSales([
            new ListingSalesAggregateDTO('l1', 'Товар', 'SKU1', 'ozon', '1000.00', 5, '400.00', 5),
        ]);
        $this->stubReturns([]);

        [$sql] = $this->captureCostQuery([]);
        self::assertNull($sql, 'При пустом скоупе SQL выполняться не должен');

        $result = $this->executeSummaryScopedTo([]);

        self::assertSame(0.0, $result['revenue']);
        self::assertSame(0.0, $result['totalCosts']);
        self::assertSame(0.0, $result['profit']);
        self::assertNull($result['marginPercent']);
    }

    /**
     * Мок final-класса через class-string без литерала: PHPStan видит MockObject, а не
     * неразрешимое пересечение final&MockObject (иначе — рост baseline).
     *
     * @param class-string $class
     */
    private function mockObject(string $class): MockObject
    {
        return $this->createMock($class);
    }

    private function asAdsFacade(object $mock): MarketplaceAdsFacade
    {
        self::assertInstanceOf(MarketplaceAdsFacade::class, $mock);

        return $mock;
    }

    /**
     * @param list<string>|null $listingIds
     *
     * @return array{0: string|null, 1: array<string, mixed>, 2: array<string, mixed>}
     */
    private function captureCostQuery(?array $listingIds): array
    {
        $capturedSql = null;
        $capturedParams = [];
        $capturedTypes = [];

        $this->stubCostQuery(
            static function (string $sql, array $params = [], array $types = []) use (
                &$capturedSql,
                &$capturedParams,
                &$capturedTypes,
            ): array {
                $capturedSql = $sql;
                $capturedParams = $params;
                $capturedTypes = $types;

                return [];
            }
        );

        $this->executeSummaryScopedTo($listingIds);

        return [$capturedSql, $capturedParams, $capturedTypes];
    }

    /**
     * @param list<string>|null $listingIds
     *
     * @return array<string, mixed>
     */
    private function executeSummaryScopedTo(?array $listingIds): array
    {
        return $this->query->getSummary(
            self::COMPANY_ID,
            'ozon',
            new \DateTimeImmutable('2026-01-01'),
            new \DateTimeImmutable('2026-01-31'),
            $listingIds,
        );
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
        $this->facade->method('getSalesAggregatesByListing')->willReturn($keyed);
    }

    /**
     * @param list<ListingReturnAggregateDTO> $returns
     */
    private function stubReturns(array $returns): void
    {
        $keyed = [];
        foreach ($returns as $r) {
            $keyed[$r->listingId] = $r;
        }
        $this->facade->method('getReturnAggregatesByListing')->willReturn($keyed);
    }

    /**
     * @param list<array{marketplace?: string, category_code: string, category_name: string, costs_amount: string, storno_amount: string, net_amount: string}> $rows
     */
    private function stubCostRows(array $rows): void
    {
        foreach ($rows as &$row) {
            $row['marketplace'] = $row['marketplace'] ?? 'ozon';
            $row['has_listing'] = false;
        }
        unset($row);
        $this->stubCostQuery(static fn (): array => $rows);
    }

    /**
     * Единственное место, где стабится Connection: PHPStan не выводит тип мока
     * и на каждый такой вызов заводит запись в baseline.
     *
     * @param callable(string, array<string, mixed>, array<string, mixed>): list<array<string, mixed>> $handler
     */
    private function stubCostQuery(callable $handler): void
    {
        $this->connection->method('fetchAllAssociative')->willReturnCallback($handler);
    }

    /**
     * @return array<string, mixed>
     */
    private function executeSummary(): array
    {
        return $this->executeSummaryFor('ozon');
    }

    /**
     * @return array<string, mixed>
     */
    private function executeSummaryFor(?string $marketplace): array
    {
        return $this->query->getSummary(
            self::COMPANY_ID,
            $marketplace,
            new \DateTimeImmutable('2026-01-01'),
            new \DateTimeImmutable('2026-01-31'),
        );
    }

    /**
     * @param list<array<string, mixed>> $widgetGroups
     *
     * @return array<string, mixed>|null
     */
    private function findGroup(array $widgetGroups, string $serviceGroup): ?array
    {
        foreach ($widgetGroups as $g) {
            if ($g['serviceGroup'] === $serviceGroup) {
                return $g;
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $widgetGroups
     *
     * @return array<string, mixed>
     */
    private function findCategory(array $widgetGroups, string $serviceGroup): array
    {
        $group = $this->findGroup($widgetGroups, $serviceGroup);
        self::assertNotNull($group);
        $category = $group['categories'][0] ?? null;
        self::assertNotNull($category);

        /* @var array<string, mixed> $category */
        return $category;
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketplaceEconomics;

use App\MarketplaceEconomics\Domain\DayEconomicsCalculator;
use App\MarketplaceEconomics\Domain\EconomicsLevel as L;
use App\MarketplaceEconomics\Domain\SkuMetrics;
use PHPUnit\Framework\TestCase;

final class SkuMetricsTest extends TestCase
{
    public function testMeasuresFallIntoColumnsAndLevelsCascade(): void
    {
        $m = new SkuMetrics();
        foreach ([
            ['sale', L::REVENUE, 100000, 2], ['return', L::REVENUE, -20000, 1], ['cost_price', L::COST_PRICE, -30000, 1],
            ['commission_brand', L::MD1, -1000, 0], ['logistics_to_last_mile', L::MD1, -2000, 0], ['logistics_back_pvz', L::MD1, -300, 0],
            ['acquiring', L::MD1, -400, 0], ['storage', L::MD1, -500, 0], ['ads_cpc', L::MD2, -6000, 0],
            ['overhead_share', L::OVERHEAD, -700, 0], ['spp', L::INFO, 9000, 0],
        ] as [$measure, $level, $amount, $qty]) {
            $m->add($measure, $level, $amount, $qty);
        }

        self::assertSame([2, 1, -1000, -2000, -300, -400, -500, 9000], [$m->salesQty, $m->returnsQty, $m->commission, $m->logisticsTo, $m->logisticsBack, $m->acquiring, $m->otherMd1, $m->spp]);
        self::assertSame([80000, 50000, 45800, 39800, 39100], [$m->revenue, $m->gross(), $m->md1(), $m->md2(), $m->full()]);
        self::assertSame([7.5, 130.3], [$m->drr(), $m->roi()]);
        self::assertNull((new SkuMetrics())->percentOfRevenue(100));
    }

    public function testCostPriceSplitsIntoSoldReturnsAndSelfBuyouts(): void
    {
        $m = new SkuMetrics();
        $m->add('cost_price', L::COST_PRICE, -90000, 3);
        $m->add('cost_price_return', L::COST_PRICE, 30000, 1);
        $m->add('cost_price', L::COST_PRICE, 60000, -2, 'self_buyout');

        self::assertSame([-90000, 30000, 60000, 0], [$m->costPriceSold(), $m->costPriceReturns, $m->costPriceSelfBuyout, $m->costPrice]);
        $sum = new SkuMetrics();
        $sum->merge($m);
        $sum->merge($m);
        self::assertSame([-180000, 60000, 120000], [$sum->costPriceSold(), $sum->costPriceReturns, $sum->costPriceSelfBuyout]);
    }

    public function testExpenseShareKeepsCompensationsNegative(): void
    {
        $m = new SkuMetrics();
        self::assertNull($m->expensePct(-100));
        $m->add('sale', L::REVENUE, 30000, 1);
        self::assertSame(3.33, $m->expensePct(-1000));
        self::assertSame(-3.33, $m->expensePct(1000));
        $m->add('return', L::REVENUE, -40000, 1);
        self::assertNull($m->expensePct(-1000));
    }

    public function testNetCostShareUsesRevenueBeforeSppAndMergedAmounts(): void
    {
        $total = new SkuMetrics();
        self::assertNull($total->netCostPricePct());
        $total->add('sale', L::REVENUE, 100000, 1);
        $total->add('spp', L::INFO, 12000, 0);
        $total->add('cost_price', L::COST_PRICE, -40000, 1);
        $total->add('cost_price_return', L::COST_PRICE, 10000, 1);
        self::assertSame(30.0, $total->netCostPricePct());
        $total->add('cost_price', L::COST_PRICE, 5000, -1, 'self_buyout');
        self::assertSame(25.0, $total->netCostPricePct());

        $other = new SkuMetrics();
        $other->add('sale', L::REVENUE, 200000, 1);
        $other->add('cost_price', L::COST_PRICE, -90000, 1);
        $total->merge($other);
        self::assertSame(38.33, $total->netCostPricePct());
    }

    public function testLevelsAreNetOfVatAndPercentsFromRevenueBeforeSpp(): void
    {
        $m = new SkuMetrics();
        $m->add('sale', L::REVENUE, 100000, 1);
        $m->add('cost_price', L::COST_PRICE, -30000, 1);
        $m->add('commission', L::MD1, -10000, 0);
        $m->add('ads_cpc', L::MD2, -5000, 0);
        $m->add('overhead_share', L::OVERHEAD, -1000, 0);
        $m->add('spp', L::INFO, 15000, 0);
        $m->add('coinvestment', L::INFO, 1000, 0);
        $m->add('ads_settlement', L::INFO, -7000, 0);
        $m->vat = -4000;

        self::assertSame([16000, 84000, 96000], [$m->spp, $m->revenueWithSpp(), $m->revenueNet()]);
        self::assertSame([66000, 56000, 51000, 50000], [$m->gross(), $m->md1(), $m->md2(), $m->full()]);
        self::assertSame([56.0, 51.0, 5.0], [$m->percentOfRevenue($m->md1()), $m->percentOfRevenue($m->md2()), $m->drr()]);
    }

    public function testFullBuyoutKeepsMarketplaceExpensesAndNoSppIncome(): void
    {
        $m = new SkuMetrics();
        foreach ([
            ['sale', L::REVENUE, 556450, 2, null], ['spp', L::INFO, 172250, 0, null],
            ['cost_price', L::COST_PRICE, -179274, 2, null], ['commission', L::MD1, -227476, 0, null],
            ['logistics_to', L::MD1, -18336, 0, null], ['acquiring', L::MD1, -15368, 0, null],
            ['logistics_to_last_mile', L::MD1, -1500, 0, 'sales_qty_share'],
            ['ads_cpc', L::MD2, -50200, 0, null], ['storage', L::OVERHEAD, -397, 0, null],
            ['storage_share', L::OVERHEAD, -80, 0, 'stock_share'],
            ['sale', L::REVENUE, -556450, -2, 'self_buyout'], ['spp', L::INFO, -172250, 0, 'self_buyout'],
            ['cost_price', L::COST_PRICE, 179274, -2, 'self_buyout'], ['commission', L::MD1, 227476, 0, 'self_buyout'],
            ['logistics_to', L::MD1, 18336, 0, 'self_buyout'], ['acquiring', L::MD1, 15368, 0, 'self_buyout'],
            ['self_buyout', L::MD2, 295270, 0, 'self_buyout'], ['self_buyout', L::EXTERNAL, -384200, 2, 'self_buyout'],
            ['logistics_to_last_mile', L::MD1, 1500, 0, 'self_buyout_pool'],
            ['storage_share', L::OVERHEAD, 80, 0, 'self_buyout_pool'], ['self_buyout', L::MD2, -1580, 0, 'self_buyout_pool'],
        ] as [$measure, $level, $amount, $qty, $key]) {
            $m->add($measure, $level, $amount, $qty, $key);
        }
        $m->vat = -18295;
        self::assertSame([0, 0, 0, 0, 2], [$m->revenue, $m->spp, $m->costPrice, $m->selfBuyout, $m->selfBuyoutQty]);
        self::assertSame([-280975, -331175, -331652], [$m->md1(), $m->md2(), $m->full()]);
        self::assertArrayNotHasKey('self_buyout', $m->costDetails());
    }

    public function testOnlyAgentFeeIsPromotionAndAllVatStaysInSales(): void
    {
        $m = new SkuMetrics();
        foreach ([
            ['sale', L::REVENUE, 300000, 3, null], ['spp', L::INFO, 30000, 0, null], ['commission', L::MD1, -60000, 0, null], ['cost_price', L::COST_PRICE, -90000, 3, null],
            // самовыкуп 1 из 3 (ключ self_buyout): доля продажи, СПП и комиссии, СМ2 +80 000, вне канона −110 000, сторно себестоимости
            ['sale', L::REVENUE, -100000, -1, 'self_buyout'], ['spp', L::INFO, -10000, 0, 'self_buyout'], ['commission', L::MD1, 20000, 0, 'self_buyout'],
            ['self_buyout', L::MD2, 80000, 0, 'self_buyout'], ['self_buyout', L::EXTERNAL, -110000, 1, 'self_buyout'], ['cost_price', L::COST_PRICE, 30000, -1, 'self_buyout'],
        ] as [$measure, $level, $amount, $qty, $key]) {
            $m->add($measure, $level, $amount, $qty, $key);
        }
        $m->vat = -45000;

        self::assertSame([2, 200000, 20000, -60000, -60000], [$m->salesQty, $m->revenue, $m->spp, $m->commission, $m->costPrice]);
        self::assertSame([-20000, 1, -20000, 0, 0], [$m->selfBuyout, $m->selfBuyoutQty, $m->ads, $m->advertising, $m->otherPromotion()]);
        self::assertSame([155000, 95000, 35000, 15000], [$m->revenueNet(), $m->gross(), $m->md1(), $m->md2()]);
        self::assertSame(10.0, $m->drr());
        // стоимость одного самовыкупа 200 ₽; доля — 1 из 3 проданных штук
        self::assertSame([20000, 33.3], [$m->selfBuyoutPerUnit(), $m->selfBuyoutShare()]);
        self::assertSame([null, null], [(new SkuMetrics())->selfBuyoutPerUnit(), (new SkuMetrics())->selfBuyoutShare()]);
        self::assertSame(-20000, $m->costDetails()['self_buyout']);
        self::assertSame('Самовыкупы', SkuMetrics::costLabel('self_buyout'));
    }

    /** Выкуп ради возврата товара — не продвижение: ДРР и CAC без него, СМ2 — с ним. */
    public function testGoodsReturnBuyoutIsOutsidePromotionButInsideMd2(): void
    {
        $build = static function (string $key): SkuMetrics {
            $m = new SkuMetrics();
            $m->add('sale', L::REVENUE, 300000, 3);
            $m->add('sale', L::REVENUE, -100000, -1, $key);
            $m->add('ads_cpc', L::MD2, -20000, 0);
            $m->add('self_buyout', L::MD2, 85000, 0, $key);
            $m->add('self_buyout', L::EXTERNAL, -120000, 1, $key);
            $m->add('cost_price', L::COST_PRICE, 30000, -1, $key);

            return $m;
        };
        $promo = $build(DayEconomicsCalculator::KEY_SELF_BUYOUT);
        $return = $build(DayEconomicsCalculator::KEY_GOODS_RETURN);

        self::assertSame([-40000, 0, 20.0], [$promo->ads, $promo->goodsReturn, $promo->drr()]);
        self::assertSame([-20000, -20000, 10.0], [$return->ads, $return->goodsReturn, $return->drr()]);
        foreach (['md2', 'full', 'totalCosts', 'otherPromotion', 'selfBuyoutPerUnit', 'selfBuyoutShare'] as $method) {
            self::assertSame($promo->{$method}(), $return->{$method}(), $method.' не зависит от цели');
        }
        self::assertSame([-20000, 1, 30000], [$return->selfBuyout, $return->selfBuyoutQty, $return->costPriceSelfBuyout]);
        self::assertSame(['ads_cpc' => -20000, 'self_buyout_return' => -20000], $return->costDetails());
        self::assertSame('Возврат товара выкупом', SkuMetrics::costLabel('self_buyout_return'));
        $promo->merge($return);
        self::assertSame([-40000, -20000, -60000, 0], [$promo->selfBuyout, $promo->goodsReturn, $promo->ads, $promo->otherPromotion()]);
    }

    public function testCostPriceOfReturnsNetsIntoCostPriceAndPerUnit(): void
    {
        $m = new SkuMetrics();
        $m->add('sale', L::REVENUE, 30000, 3);
        $m->add('return', L::REVENUE, -10000, 1);
        $m->add('cost_price', L::COST_PRICE, -24000, 3);
        $m->add('cost_price_return', L::COST_PRICE, 8000, 1);

        // те же цифры, что у одной строки нетто −16 000 на 2 шт.
        self::assertSame([-16000, 8000, 2], [$m->costPrice, $m->costPricePerUnit(), $m->salesQty - $m->returnsQty]);
    }

    public function testPerUnitCostsUseNetUnitsAndRoundAfterAggregation(): void
    {
        $m = new SkuMetrics();
        $m->add('sale', L::REVENUE, 30000, 3);
        $m->add('return', L::REVENUE, -10000, 1);
        $m->add('cost_price', L::COST_PRICE, -16000, 2);
        $m->add('logistics_to', L::MD1, -511, 0);
        $m->add('logistics_back', L::MD1, -91, 0);
        $m->add('ads_cpc', L::MD2, -703, 0);
        $m->add('ads_settlement', L::INFO, -703, 0);

        self::assertSame(8000, $m->costPricePerUnit());
        self::assertSame(301, $m->logisticsPerUnit());
        self::assertSame(352, $m->cacPerUnit());

        $other = new SkuMetrics();
        $other->add('sale', L::REVENUE, 1000, 1);
        $other->add('ads_pay_per_order', L::MD2, 400, 0);
        self::assertSame(-400, $other->cacPerUnit());
        $m->merge($other);
        self::assertSame(5333, $m->costPricePerUnit());
        self::assertSame(201, $m->logisticsPerUnit());
        self::assertSame(101, $m->cacPerUnit());
    }

    public function testFullyReturnedSalesHaveNoPerUnitCosts(): void
    {
        $m = new SkuMetrics();
        $m->add('sale', L::REVENUE, 10000, 1);
        $m->add('return', L::REVENUE, -10000, 1);
        $m->add('logistics_back', L::MD1, -500, 0);
        self::assertNull($m->costPricePerUnit());
        self::assertNull($m->logisticsPerUnit());
        self::assertNull($m->cacPerUnit());
    }

    public function testReturnsFromEarlierSalesKeepTheSignedDenominator(): void
    {
        $m = new SkuMetrics();
        $m->add('sale', L::REVENUE, 10000, 1);
        $m->add('return', L::REVENUE, -30000, 3);
        $m->add('logistics_back', L::MD1, -500, 0);

        self::assertSame(-250, $m->logisticsPerUnit());
    }

    public function testAverageCheckUsesRevenueBeforeSppAndNetUnits(): void
    {
        $metrics = new SkuMetrics();
        $metrics->add('sale', L::REVENUE, 33000, 3);
        $metrics->add('return', L::REVENUE, -10001, 1);
        $metrics->add('spp', L::INFO, 2000, 0);
        $metrics->vat = -1000;

        self::assertSame(11500, $metrics->averageCheck());

        $other = new SkuMetrics();
        $other->add('sale', L::REVENUE, 4000, 1);
        $metrics->merge($other);
        self::assertSame(9000, $metrics->averageCheck());

        $metrics->add('return', L::REVENUE, -27000, 3);
        self::assertNull($metrics->averageCheck());
    }

    public function testReturnsAndPerUnitMarginsUseNetUnitsAfterMerging(): void
    {
        $m = new SkuMetrics();
        $m->add('sale', L::REVENUE, 100000, 3);
        $m->add('cost_price', L::COST_PRICE, -20000, 3);
        $m->add('commission', L::MD1, -301, 0);
        $m->add('ads_cpc', L::MD2, -500, 0);
        $m->add('fine', L::OVERHEAD, -200, 0);
        $m->vat = -1000;
        $other = new SkuMetrics();
        $other->add('return', L::REVENUE, -30000, 1);
        $other->add('compensation', L::OVERHEAD, 101, 0);
        $m->merge($other);

        self::assertSame(-30000, $m->returnsAmount);
        self::assertSame(-900, $m->totalCosts());
        self::assertSame(151, $m->commissionPerUnit());
        self::assertSame([24350, 24100, 24050], [$m->md1PerUnit(), $m->md2PerUnit(), $m->fullPerUnit()]);
        self::assertSame(240.5, $m->roi());
        $m->add('return', L::REVENUE, -70000, 2);
        self::assertSame([null, null, null, null], [$m->commissionPerUnit(), $m->md1PerUnit(), $m->md2PerUnit(), $m->fullPerUnit()]);
        $m->add('return', L::REVENUE, -10000, 1);
        self::assertSame(31900, $m->fullPerUnit());
        self::assertNull($other->roi());
    }

    public function testPromotionPartsAndCostDetailsBalanceAfterAllocation(): void
    {
        $m = new SkuMetrics();
        $m->add('ads_allocated', L::MD2, -700, 0, 'legacy_clicks_share');
        $m->add('ads_allocated', L::MD2, -300, 0, 'legacy_order_share');
        $m->add('subscription', L::MD2, -500, 0);
        $m->add('promo_premium', L::MD2, -150, 0);
        $m->add('promo_reviews', L::MD2, -400, 0);
        $m->add('storage_share', L::OVERHEAD, -60, 0, 'stock_share');
        $m->add('commission', L::MD1, -70, 0);
        $m->add('ads_settlement', L::INFO, -700, 0);

        self::assertSame([-1000, -650, -400, -2050], [$m->advertising, $m->subscriptions, $m->otherPromotion(), $m->ads]);
        self::assertSame(-700, $m->costDetails()['ads_cpc']);
        $other = new SkuMetrics();
        $other->add('ads_allocated', L::MD2, 700, 0, 'legacy_clicks_share');
        $other->add('ads_cpc', L::MD2, -720, 0);
        $other->add('commission', L::MD1, 70, 0);
        $other->add('compensation', L::OVERHEAD, 10, 0);
        $m->merge($other);

        self::assertSame(-1020, $m->advertising);
        self::assertSame(-720, $m->costDetails()['ads_cpc']);
        self::assertArrayNotHasKey('commission', $m->costDetails());
        self::assertArrayNotHasKey('ads_settlement', $m->costDetails());
        self::assertSame($m->totalCosts(), array_sum($m->costDetails()));
    }

    public function testStockTotalsKeepUnknownSeparateFromZero(): void
    {
        $totals = new SkuMetrics();
        $unpriced = new SkuMetrics();
        $unpriced->setStock(2.5, null);
        self::assertNull($totals->stockQty());
        $totals->merge($unpriced);
        self::assertNull($totals->stockValue());

        $zero = new SkuMetrics();
        $zero->setStock(0, null);
        self::assertSame(0, $zero->stockValue());
        $priced = new SkuMetrics();
        $priced->setStock(1.125, '12.00');
        $totals->merge($priced);
        $totals->merge($zero);
        self::assertSame([3.625, 1350, 1], [$totals->stockQty(), $totals->stockValue(), $totals->stockMissingPrices()]);
        self::assertSame(0, $totals->full());
    }

    public function testMergeAddsVat(): void
    {
        $a = new SkuMetrics();
        $a->vat = -500;
        $b = new SkuMetrics();
        $b->vat = 200;
        $a->merge($b);

        self::assertSame(-300, $a->vat);
    }
}

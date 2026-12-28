<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketplaceAnalytics\Infrastructure\Query;

use App\Marketplace\DTO\ListingRevenueWithSppDTO;
use App\Marketplace\DTO\ListingSalesAggregateDTO;
use App\MarketplaceAnalytics\Infrastructure\Query\UnitBuyouts;
use App\MarketplaceEconomics\Application\DTO\DirectSelfBuyout;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class UnitBuyoutsTest extends TestCase
{
    /** Цена с СПП известна не у всех продаж дня: отметка с ценой берёт свою оплату, без цены — среднюю известных. */
    #[TestWith([true, 400000, 25000])]
    #[TestWith([false, 400000, 200000])]
    #[TestWith([true, 10000, 10000])]
    public function testBuyerPriceWhenDayHasUnknownPrices(bool $priced, int $known, int $expected): void
    {
        $buyouts = new UnitBuyouts();
        $buyouts->add(
            ['2026-09-14' => new DirectSelfBuyout(1, 39000, 25000, 0, 0, 0, 0, 0, 0, 0, 0, priced: $priced)],
            new ListingSalesAggregateDTO('l1', 'Товар', 'SKU', 'ozon', '5390.00', 2, '0.00', 0),
            new ListingRevenueWithSppDTO('l1', '4000.00', '0.00', 1, 0, ['2026-09-14' => ['qty' => 2, 'priced' => 0, 'cost' => 0, 'sales' => $known, 'net' => $known, 'rate' => 0, 'missing' => true]]),
        );

        self::assertSame([39000, $expected], [$buyouts->revenue, $buyouts->buyerPrice]);
    }

    /** Оплата в составе расхода — вся, а не ограниченная известными ценами дня: иначе статьи не сойдутся с расходом. */
    #[TestWith([false, 3810])]
    #[TestWith([true, 2381])]
    public function testExpensePartsAddUpToExpense(bool $missing, int $vat): void
    {
        $buyouts = new UnitBuyouts();
        $buyouts->add(
            ['2026-09-14' => new DirectSelfBuyout(1, 100000, 80000, 3810, 40000, 15000, 10000, 1000, 10000, 40000, 59810, lastMile: 4000)],
            new ListingSalesAggregateDTO('l1', 'Товар', 'SKU', 'ozon', '2000.00', 2, '800.00', 2),
            new ListingRevenueWithSppDTO('l1', '1000.00', '0.00', 1, 0, ['2026-09-14' => ['qty' => 2, 'priced' => 2, 'cost' => 80000, 'sales' => 100000, 'net' => 100000, 'rate' => 5, 'missing' => $missing]]),
            ['2026-09-14' => 600],
        );

        $parts = array_column($buyouts->expenseParts(), 'amount', 'code');
        self::assertSame([
            'payment' => 80000, 'revenue' => -100000, 'commission' => 15000, 'logistics' => 10000,
            'acquiring' => 1000, 'vat' => $vat, 'fee' => 10000, 'loss' => 40000,
        ], $parts);
        self::assertSame($buyouts->expense, array_sum($parts));
        $columns = $buyouts->columns(1, 1000.0, 0.0);
        self::assertSame([800.0, 10.0, $vat / 100], [$columns['buyoutPayment'], $columns['buyoutAcquiring'], $columns['buyoutVat']]);
    }

    /** Расходы на возврат товара — расход самовыкупа, но не продвижение; пересчитанный НДС делится по штукам. */
    #[TestWith([false, 24905])]
    #[TestWith([true, 24191])]
    public function testGoodsReturnExpenseIsNotPromotion(bool $missing, int $goodsReturn): void
    {
        $buyouts = new UnitBuyouts();
        $buyouts->add(
            ['2026-09-14' => new DirectSelfBuyout(2, 100000, 80000, 3810, 40000, 15000, 10000, 1000, 10000, 30000, 49810, goodsReturnQuantity: 1, goodsReturnExpense: 24905)],
            new ListingSalesAggregateDTO('l1', 'Товар', 'SKU', 'ozon', '2000.00', 4, '800.00', 4),
            new ListingRevenueWithSppDTO('l1', '1000.00', '0.00', 1, 0, ['2026-09-14' => ['qty' => 4, 'priced' => 4, 'cost' => 80000, 'sales' => 100000, 'net' => 100000, 'rate' => 5, 'missing' => $missing]]),
        );
        $columns = $buyouts->columns(2, 1000.0, 100.0);

        self::assertSame($goodsReturn, $buyouts->goodsReturn);
        self::assertSame($goodsReturn / 100, $columns['buyoutGoodsReturn']);
        self::assertSame(round(100 + ($buyouts->expense - $goodsReturn) / 100, 2), $columns['promotion']);
        self::assertSame(round($columns['promotion'] / 10, 2), $columns['promotionDrr']);
    }
}

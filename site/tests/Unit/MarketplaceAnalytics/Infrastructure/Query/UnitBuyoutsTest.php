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
}

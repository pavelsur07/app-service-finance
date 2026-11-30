<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketplaceSalesPlan;

use App\MarketplaceSalesPlan\Domain\SalesFigures;
use PHPUnit\Framework\TestCase;

final class SalesFiguresTest extends TestCase
{
    public function testAveragesRoundHalfKopeckUpAndSumAdds(): void
    {
        $figures = (new SalesFigures(2, 101, 3))->add(new SalesFigures(1, 0, 0));

        self::assertSame(3, $figures->qty);
        self::assertSame(34, $figures->averageCheckMinor(), '101 / 3 = 33,67 → 34');
        self::assertSame(1, $figures->unitCostMinor(), '3 / 3 = 1');
        self::assertSame(98, $figures->grossProfitMinor());
        self::assertSame(51, (new SalesFigures(2, 101))->averageCheckMinor(), '50,5 → 51');
        self::assertSame(-51, (new SalesFigures(2, -101))->averageCheckMinor(), 'минус — по модулю');
    }

    public function testNoUnitsGiveNoAverages(): void
    {
        $figures = new SalesFigures(0, 500, 100);

        self::assertNull($figures->averageCheckMinor());
        self::assertNull($figures->unitCostMinor());
        self::assertSame(400, $figures->grossProfitMinor());
    }
}

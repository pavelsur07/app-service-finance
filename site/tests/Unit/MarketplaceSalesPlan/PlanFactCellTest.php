<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketplaceSalesPlan;

use App\MarketplaceSalesPlan\Domain\PlanFactCell;
use App\MarketplaceSalesPlan\Domain\SalesFigures;
use PHPUnit\Framework\TestCase;

final class PlanFactCellTest extends TestCase
{
    public function testDeviationAndCompletion(): void
    {
        $cell = new PlanFactCell(new SalesFigures(10, 100_000, 40_000), new SalesFigures(7, 77_000, 28_000));

        self::assertSame(-3, $cell->qtyDeviation());
        self::assertSame('70.0', $cell->qtyCompletion());
        self::assertSame(-23_000, $cell->amountDeviation());
        self::assertSame('77.0', $cell->amountCompletion());
        self::assertSame(60_000, $cell->plan->grossProfitMinor(), 'валовая прибыль = сумма − себестоимость');
        self::assertSame(49_000, $cell->fact->grossProfitMinor());
        self::assertSame(-11_000, $cell->grossProfitDeviation());
    }

    public function testZeroPlanHasNoCompletionAndZeroQtyHasNoCheck(): void
    {
        $cell = new PlanFactCell(new SalesFigures(), new SalesFigures(5, 5_000, 0));

        self::assertNull($cell->qtyCompletion());
        self::assertNull($cell->amountCompletion());
        self::assertSame(5, $cell->qtyDeviation());
        self::assertNull($cell->plan->averageCheckMinor());
    }

    public function testCompletionRoundsHalfUpToOneDigit(): void
    {
        self::assertSame('66.7', (new PlanFactCell(new SalesFigures(3), new SalesFigures(2)))->qtyCompletion());
        self::assertSame('133.3', (new PlanFactCell(new SalesFigures(3), new SalesFigures(4)))->qtyCompletion());
        self::assertSame('0.0', (new PlanFactCell(new SalesFigures(3), new SalesFigures()))->qtyCompletion());
    }

    public function testCompletionOfHugeAmountsDoesNotOverflow(): void
    {
        $plan = intdiv(\PHP_INT_MAX, 2);
        $cell = new PlanFactCell(new SalesFigures(1, $plan), new SalesFigures(1, $plan + 1));

        self::assertSame('100.0', $cell->amountCompletion());
    }

    public function testMergeAddsEverythingAndNullPlusNumberIsNumber(): void
    {
        $a = new PlanFactCell(new SalesFigures(1, 10, 5), new SalesFigures(2, 20, 6));
        $b = new PlanFactCell(new SalesFigures(3, 30, 7), new SalesFigures(4, 40, 8), 9, 2, 3);

        $sum = $a->merge($b);

        self::assertEquals(new SalesFigures(4, 40, 12), $sum->plan);
        self::assertEquals(new SalesFigures(6, 60, 14), $sum->fact);
        self::assertSame([9, 2, 3], [$sum->orderedQty, $sum->inTransitQty, $sum->cancelledQty]);
        self::assertSame([18, 4, 6], [$sum->merge($b)->orderedQty, $sum->merge($b)->inTransitQty, $sum->merge($b)->cancelledQty]);
        self::assertNull($a->merge($a)->orderedQty, 'null + null = null');
    }
}

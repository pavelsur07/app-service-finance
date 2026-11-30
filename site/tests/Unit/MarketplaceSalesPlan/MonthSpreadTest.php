<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketplaceSalesPlan;

use App\MarketplaceSalesPlan\Domain\MonthSpread;
use PHPUnit\Framework\TestCase;

final class MonthSpreadTest extends TestCase
{
    public function testHundredOverThirtyDaysGivesOnlyThreesAndFours(): void
    {
        $days = MonthSpread::spread(100, 30);

        self::assertCount(30, $days);
        self::assertSame(100, array_sum($days));
        self::assertSame([3, 4], array_values(array_unique(array_merge([3, 4], $days))));
    }

    public function testFewUnitsGoToSeparateDays(): void
    {
        $days = MonthSpread::spread(5, 30);

        self::assertSame(5, array_sum($days));
        self::assertCount(5, array_filter($days, static fn (int $qty): bool => 1 === $qty));
        self::assertCount(25, array_filter($days, static fn (int $qty): bool => 0 === $qty));
    }

    public function testZeroGivesZeroForEveryDay(): void
    {
        self::assertSame(array_fill(0, 31, 0), MonthSpread::spread(0, 31));
    }

    public function testEvenSplitIsExact(): void
    {
        self::assertSame(array_fill(0, 28, 1), MonthSpread::spread(28, 28));
    }

    public function testNoDaysIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        MonthSpread::spread(7, 0);
    }

    public function testNegativeTotalIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        MonthSpread::spread(-1, 30);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketplaceSalesPlan;

use App\MarketplaceSalesPlan\Domain\CohortMaturity;
use PHPUnit\Framework\TestCase;

final class CohortMaturityTest extends TestCase
{
    public function testDayIsOpenForThirtyDays(): void
    {
        $today = new \DateTimeImmutable('2026-11-30');

        self::assertTrue(CohortMaturity::isOpen(new \DateTimeImmutable('2026-10-31'), $today), '30 дней назад — дозревает');
        self::assertFalse(CohortMaturity::isOpen(new \DateTimeImmutable('2026-10-30'), $today), '31 день назад — закрыт');
        self::assertTrue(CohortMaturity::isOpen(new \DateTimeImmutable('2026-12-05'), $today), 'будущее — дозревает');
    }
}

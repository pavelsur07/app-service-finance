<?php

declare(strict_types=1);

namespace App\Tests\Unit\Deals;

use App\Deals\Exception\ValidationFailed;
use App\Deals\Service\DealSales;
use App\Shared\Domain\ValueObject\Money;
use PHPUnit\Framework\TestCase;

final class ResidualVatTest extends TestCase
{
    public function testRejectOverdraw(): void
    {
        $this->expectException(ValidationFailed::class);
        DealSales::offsetVat(self::rub(101), self::rub(100), self::rub(0), 0);
    }

    public function testSmallPartsCannotLeaveMoreVatThanGross(): void
    {
        $vat = self::rub(12)->includedVat(22);
        for ($i = 12; $i > 0; --$i) {
            $part = DealSales::offsetVat(self::rub(1), self::rub($i), $vat, 22);
            self::assertContains($part->amountMinor(), [0, 1]);
            $vat = $vat->subtract($part);
        }
        self::assertTrue($vat->isZero());
    }

    public function testLastPartConsumesExactRemainingTax(): void
    {
        self::assertSame(1, DealSales::offsetVat(self::rub(2), self::rub(2), self::rub(1), 22)->amountMinor());
        self::assertTrue(DealSales::offsetVat(self::rub(2), self::rub(2), self::rub(0), 0)->isZero());
    }

    private static function rub(int $minor): Money
    {
        return Money::fromMinor($minor, 'RUB');
    }
}

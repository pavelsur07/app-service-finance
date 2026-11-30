<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketplaceSalesPlan;

use App\MarketplaceSalesPlan\Domain\SalesPlanCell;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SalesPlanCellTest extends TestCase
{
    private const LISTING = '01936f3a-0000-7000-8000-000000000001';

    public function testAmountsAreQuantityTimesUnitPrices(): void
    {
        $cell = SalesPlanCell::fromUnitPrices(self::LISTING, '2026-12-01', 3, 199_000, 85_050);

        self::assertSame(3, $cell->salesQty);
        self::assertSame(597_000, $cell->salesAmountMinor);
        self::assertSame(255_150, $cell->costAmountMinor);
        self::assertSame('2026-12-01|'.self::LISTING, $cell->key());
    }

    public function testZeroQuantityIsDeletionCell(): void
    {
        $cell = SalesPlanCell::fromUnitPrices(self::LISTING, '2026-12-01', 0, 199_000, 85_050);

        self::assertTrue($cell->isDeletion());
        self::assertSame(0, $cell->salesAmountMinor);
    }

    public function testListingIdIsNormalizedToLowerCase(): void
    {
        $cell = SalesPlanCell::fromUnitPrices(strtoupper(self::LISTING), '2026-12-01', 1, 100, 0);

        self::assertSame(self::LISTING, $cell->listingId);
    }

    /**
     * @return iterable<string, array{string, string, int, int, int}>
     */
    public static function invalidCells(): iterable
    {
        yield 'не UUID' => ['listing-1', '2026-12-01', 1, 100, 0];
        yield 'дата не Y-m-d' => [self::LISTING, '01.12.2026', 1, 100, 0];
        yield 'нет такого дня' => [self::LISTING, '2026-02-30', 1, 100, 0];
        yield 'отрицательное количество' => [self::LISTING, '2026-12-01', -1, 100, 0];
        yield 'отрицательный чек' => [self::LISTING, '2026-12-01', 1, -100, 0];
        yield 'отрицательная себестоимость' => [self::LISTING, '2026-12-01', 1, 100, -1];
        yield 'количество сверх предела' => [self::LISTING, '2026-12-01', SalesPlanCell::MAX_QTY + 1, 100, 0];
        yield 'цена сверх предела' => [self::LISTING, '2026-12-01', 1, SalesPlanCell::MAX_UNIT_PRICE_MINOR + 1, 0];
    }

    #[DataProvider('invalidCells')]
    public function testInvalidCellIsRejected(string $listingId, string $date, int $qty, int $check, int $cost): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SalesPlanCell::fromUnitPrices($listingId, $date, $qty, $check, $cost);
    }
}

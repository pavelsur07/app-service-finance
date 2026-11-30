<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketplaceSalesPlan;

use App\MarketplaceSalesPlan\Domain\ListingMatcher;
use PHPUnit\Framework\TestCase;

final class ListingMatcherTest extends TestCase
{
    public function testCyrillicSizeFindsLatinListing(): void
    {
        self::assertSame('b', ListingMatcher::match([['id' => 'a', 'size' => 'S'], ['id' => 'b', 'size' => 'M']], ' м '));
    }

    public function testSingleListingWithoutSizeMatchIsTaken(): void
    {
        self::assertSame('a', ListingMatcher::match([['id' => 'a', 'size' => 'XL']], 'UNKNOWN'));
    }

    public function testTwoListingsWithoutSizeMatchGiveNothing(): void
    {
        self::assertNull(ListingMatcher::match([['id' => 'a', 'size' => 'S'], ['id' => 'b', 'size' => 'M']], 'L'));
        self::assertNull(ListingMatcher::match([], 'M'));
    }

    public function testEmptySizeTakesSmallestIdLikeCanon(): void
    {
        self::assertSame('a', ListingMatcher::match([['id' => 'b', 'size' => 'M'], ['id' => 'a', 'size' => '']], ''), 'порядок ответа не важен — как TranslateOzonDayAction, по id');
    }
}

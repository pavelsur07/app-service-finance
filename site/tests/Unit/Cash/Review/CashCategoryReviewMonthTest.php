<?php

declare(strict_types=1);

namespace App\Tests\Unit\Cash\Review;

use App\Cash\Application\DTO\CashCategoryReviewMonth;
use PHPUnit\Framework\TestCase;

final class CashCategoryReviewMonthTest extends TestCase
{
    public function testChoicesAreTwelveCompleteMonthsFromTheLastOne(): void
    {
        // 31 число: «минус месяц» без первого дня дал бы пропуски.
        $choices = CashCategoryReviewMonth::choices(new \DateTimeImmutable('2026-12-31 23:59:00'));

        self::assertCount(12, $choices);
        self::assertSame(['2026-11', '2026-10', '2026-09'], array_map(static fn (CashCategoryReviewMonth $m): string => $m->key(), \array_slice($choices, 0, 3)));
        self::assertSame('2025-12', $choices[11]->key());
        self::assertSame('ноябрь 2026', $choices[0]->label());
        self::assertSame('2026-11-01 00:00:00', $choices[0]->start->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-01 00:00:00', $choices[0]->next()->format('Y-m-d H:i:s'));
        self::assertSame('2026-11-30 23:59:59', $choices[0]->end()->format('Y-m-d H:i:s'));
    }

    public function testFromKeyAcceptsOnlyAvailableMonths(): void
    {
        $now = new \DateTimeImmutable('2026-12-11');

        self::assertSame('2026-10', CashCategoryReviewMonth::fromKey('2026-10', $now)?->key());
        foreach (['2026-12', '2025-11', '2026-1', 'nope', '', null, ['2026-10']] as $bad) {
            self::assertNull(CashCategoryReviewMonth::fromKey($bad, $now));
        }
    }
}

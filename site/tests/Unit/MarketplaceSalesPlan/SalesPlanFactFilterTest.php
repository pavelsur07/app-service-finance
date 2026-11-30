<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketplaceSalesPlan;

use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFactFilter;
use App\MarketplaceSalesPlan\Exception\InvalidSalesPlanException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SalesPlanFactFilterTest extends TestCase
{
    public function testDefaultIsWholeCurrentMonthByDays(): void
    {
        $filter = SalesPlanFactFilter::fromQuery([], new \DateTimeImmutable('2026-11-30 10:00'));

        self::assertSame(['2026-11-01', '2026-11-30'], [$filter->from->format('Y-m-d'), $filter->to->format('Y-m-d')]);
        self::assertSame(['day', 'dynamics', 'plan_qty', 'desc'], [$filter->step, $filter->view, $filter->sort, $filter->dir]);
        self::assertSame(['from' => '2026-11-01', 'to' => '2026-11-30', 'step' => 'day', 'view' => 'dynamics'], $filter->toQuery());
    }

    public function testFullYearIsAllowed(): void
    {
        $filter = SalesPlanFactFilter::fromQuery(['from' => '2024-01-01', 'to' => '2024-12-31', 'step' => 'month', 'view' => 'listings', 'sort' => 'fact_qty', 'dir' => 'asc', 'channel' => 'ozon', 'q' => ' хит ', 'tags' => ['44444444-4444-4444-4444-00000000510A', 'x']], new \DateTimeImmutable('2026-11-30'));

        self::assertSame(366, $filter->days());
        self::assertSame(['month', 'listings', 'fact_qty', 'asc', 'ozon', 'хит'], [$filter->step, $filter->view, $filter->sort, $filter->dir, $filter->channel, $filter->search]);
        self::assertSame(['44444444-4444-4444-4444-00000000510a'], $filter->tagIds);
    }

    public function testUnknownSortFallsBackToDefault(): void
    {
        $filter = SalesPlanFactFilter::fromQuery(['sort' => 'drop table', 'dir' => 'sideways'], new \DateTimeImmutable('2026-11-30'));

        self::assertSame(['plan_qty', 'desc'], [$filter->sort, $filter->dir]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidQueries(): iterable
    {
        yield '367 дней' => [['from' => '2025-01-01', 'to' => '2026-01-02']];
        yield 'нет такого дня' => [['from' => '2026-02-30', 'to' => '2026-03-01']];
        yield 'не дата' => [['from' => '01.11.2026', 'to' => '2026-11-30']];
        yield 'начало позже конца' => [['from' => '2026-11-30', 'to' => '2026-11-01']];
        yield 'шаг' => [['step' => 'year']];
        yield 'вид' => [['view' => 'chart']];
        yield 'маркетплейс' => [['channel' => 'yandex']];
    }

    /**
     * @param array<string, mixed> $query
     */
    #[DataProvider('invalidQueries')]
    public function testInvalidQueryIsRejected(array $query): void
    {
        $this->expectException(InvalidSalesPlanException::class);

        SalesPlanFactFilter::fromQuery($query, new \DateTimeImmutable('2026-11-30'));
    }
}

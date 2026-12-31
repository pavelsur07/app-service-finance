<?php

declare(strict_types=1);

namespace App\Tests\Unit\Balance\Domain\Policy;

use App\Balance\Domain\Policy\ReportCompareDate;
use App\Balance\Exception\BalanceLedgerException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReportCompareDateTest extends TestCase
{
    #[DataProvider('dates')]
    public function testResolves(?string $expected, string $date, string $requested, ?string $start): void
    {
        self::assertSame($expected, ReportCompareDate::resolve($date, $requested, $start));
    }

    /** @return iterable<string, array{string|null, string, string, string|null}> */
    public static function dates(): iterable
    {
        yield 'конец прошлого месяца' => ['2026-11-30', '2026-12-31', '', '2026-01-01'];
        yield 'февраль после 31 марта' => ['2026-02-28', '2026-03-31', '', '2026-01-01'];
        yield 'через год' => ['2025-12-31', '2026-01-01', '', '2025-12-31'];
        yield 'учёт тогда не вёлся' => [null, '2026-12-31', '', '2026-12-01'];
        yield 'учёт не начат' => [null, '2026-12-31', '', null];
        yield 'без сравнения' => [null, '2026-12-31', 'none', '2026-01-01'];
        yield 'своя дата' => ['2026-12-30', '2026-12-31', '2026-12-30', '2026-01-01'];
        yield 'своя дата до начала учёта' => ['2025-06-01', '2026-12-31', '2025-06-01', '2026-01-01'];
    }

    #[DataProvider('refused')]
    public function testRefuses(string $requested): void
    {
        $this->expectException(BalanceLedgerException::class);
        ReportCompareDate::resolve('2026-12-31', $requested, '2026-01-01');
    }

    /** @return iterable<string, array{string}> */
    public static function refused(): iterable
    {
        yield 'та же дата' => ['2026-12-31'];
        yield 'позже' => ['2027-01-01'];
        yield 'нет такой даты' => ['2026-02-30'];
        yield 'не дата' => ['вчера'];
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketplaceSalesPlan;

use App\MarketplaceSalesPlan\Domain\RubleAmount;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RubleAmountTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?int}>
     */
    public static function values(): iterable
    {
        yield 'целое' => ['1990', 199_000];
        yield 'запятая' => ['1990,5', 199_050];
        yield 'пробелы разрядов' => ["1\u{00A0}990.50", 199_050];
        yield 'ноль' => ['0', 0];
        yield 'предел' => ['100000000', 10_000_000_000];
        yield 'сверх предела' => ['100000000.01', null];
        yield 'три знака' => ['100.001', null];
        yield 'минус' => ['-1', null];
        yield 'экспонента' => ['4.0E-7', null];
        yield 'пусто' => ['', null];
        yield 'текст' => ['abc', null];
    }

    #[DataProvider('values')]
    public function testParse(string $value, ?int $expected): void
    {
        self::assertSame($expected, RubleAmount::parse($value));
    }
}

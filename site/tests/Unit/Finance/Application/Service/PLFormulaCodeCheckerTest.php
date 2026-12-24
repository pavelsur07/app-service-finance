<?php

declare(strict_types=1);

namespace App\Tests\Unit\Finance\Application\Service;

use App\Finance\Application\Service\PLFormulaCodeChecker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PLFormulaCodeCheckerTest extends TestCase
{
    /**
     * @param list<string> $knownCodes
     * @param list<string> $expected
     */
    #[DataProvider('unknownCodes')]
    public function testUnknownCodes(string $formula, array $knownCodes, array $expected): void
    {
        self::assertSame($expected, (new PLFormulaCodeChecker())->unknownCodes([$formula], $knownCodes));
    }

    /** @return iterable<string, array{string, list<string>, list<string>}> */
    public static function unknownCodes(): iterable
    {
        yield 'все коды известны' => ['(REVENUE - COGS) / REVENUE * 100', ['REVENUE', 'COGS'], []];
        yield 'неизвестный код, число — не код' => ['(REVENUE - COGS) / OLD_METRIC * 100', ['REVENUE', 'COGS'], ['OLD_METRIC']];
        yield 'системные переменные законны' => ['REVENUE * TAX_RATE / 100 - VAT_RATE + FX_DIFFERENCE', ['REVENUE'], []];
        yield 'код с дефисом известен целиком' => ['NET-PROFIT / REVENUE', ['NET-PROFIT', 'NET', 'REVENUE'], []];
        yield 'дефис как вычитание' => ['REVENUE-COGS', ['REVENUE'], ['COGS']];
        yield 'короткий код не съедает часть длинного' => ['NET_PROFIT', ['NET'], ['NET_PROFIT']];
        yield 'кириллица и повтор' => ['ВЫРУЧКА + COGS + ВЫРУЧКА', [], ['COGS', 'ВЫРУЧКА']];
        yield 'функции известны, если их передали' => ['SAFE_DIV(REVENUE, SUM(COGS, X))', ['REVENUE', 'COGS', ...PLFormulaCodeChecker::FUNCTIONS], ['X']];
        yield 'число в научной записи' => ['REVENUE * 1E10', ['REVENUE'], []];
    }

    public function testUsedCodesMasksLongerCodesFirst(): void
    {
        $checker = new PLFormulaCodeChecker();

        self::assertSame(['NET-PROFIT', 'REVENUE'], $checker->usedCodes('NET-PROFIT / REVENUE', ['NET', 'REVENUE', 'NET-PROFIT']));
        self::assertSame([], $checker->usedCodes('REVENUE_TOTAL', ['REVENUE']));
    }

    public function testReferencesMatchesWholeCodeOnly(): void
    {
        $checker = new PLFormulaCodeChecker();

        self::assertTrue($checker->references('OLD * 2', 'OLD'));
        self::assertFalse($checker->references('OLD_METRIC * 2', 'OLD'));
    }
}

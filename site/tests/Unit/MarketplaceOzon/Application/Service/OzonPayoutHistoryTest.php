<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketplaceOzon\Application\Service;

use App\MarketplaceOzon\Application\Service\OzonPayoutHistory;
use PHPUnit\Framework\TestCase;

final class OzonPayoutHistoryTest extends TestCase
{
    public function testDebtPayoutsAndExpectedPayout(): void
    {
        $days = [
            '2026-12-10' => self::day(0, 500.10, []),
            '2026-12-01' => self::day(1000, 0, [-1000]),
            '2026-12-02' => self::day(0, 100, []),
            '2026-12-03' => self::day(100, 0, [40.5, 59.5]),
            '2026-12-09' => self::day(0, 0, [12.34]),
        ];

        $c = OzonPayoutHistory::build('cab', $days);

        self::assertNotNull($c);
        self::assertSame('2026-12-10', $c->asOf->format('Y-m-d'), 'долг — на последний день');
        self::assertSame(50010, $c->debtMinor);
        self::assertSame('RUB', $c->currency);
        self::assertSame(['2026-12-09', '2026-12-03', '2026-12-01'], array_map(static fn ($p): string => $p->date->format('Y-m-d'), $c->payouts), 'новые первыми, дни без выплат пропущены');
        self::assertSame([1234, 10000, 100000], array_map(static fn ($p): int => $p->amountMinor, $c->payouts), 'выплата — модуль суммы дня');
        // интервалы 2 и 6 дней → нижняя медиана 2
        self::assertSame('2026-12-11', $c->expectedPayout?->format('Y-m-d'));
        self::assertFalse($c->payoutOverdue, 'данные до 10.12 — об 11.12 судить рано');
        self::assertSame(0, $c->brokenDays);

        $days['2026-12-12'] = self::day(500.10, 500.10, []);
        $late = OzonPayoutHistory::build('cab', $days);
        self::assertNotNull($late);
        self::assertTrue($late->payoutOverdue, 'данные дошли до 12.12, выплаты 11.12 не было');
    }

    public function testBrokenContinuityIsCountedOnlyForAdjacentDays(): void
    {
        $c = OzonPayoutHistory::build('cab', [
            '2026-12-01' => self::day(0, 100, []),
            '2026-12-02' => self::day(90, 90, []), // ≠ 100 вчера, не погашено
            '2026-12-05' => self::day(10, 10, []), // разрыв в днях — не сравнивается
        ]);

        self::assertNotNull($c);
        self::assertSame(1, $c->brokenDays);
        self::assertNull($c->expectedPayout, 'выплат нет — прогноза нет');
    }

    public function testSeamsThatCancelOutDoNotBreakTheChain(): void
    {
        // прод 19.12.2026 (b57d7682): +42,57, −27,82, −14,75 на стыках вокруг выплаты
        $c = OzonPayoutHistory::build('cab', [
            '2026-12-15' => self::day(0, 2749987.89, []),
            '2026-12-16' => self::day(2750030.46, 1951609.33, [-895690.48]),
            '2026-12-17' => self::day(1951581.51, 2071996.58, []),
            '2026-12-18' => self::day(2071981.83, 2100000, []),
        ]);

        self::assertNotNull($c);
        self::assertSame(0, $c->brokenDays, 'расхождения стыков гасятся');
        self::assertSame(210000000, $c->debtMinor);

        $drift = OzonPayoutHistory::build('cab', [
            '2026-12-15' => self::day(0, 100, []),
            '2026-12-16' => self::day(105.2, 50, []),
            '2026-12-17' => self::day(44.8, 10, []),
            '2026-12-18' => self::day(10.01, 10, []),
        ]);
        self::assertNotNull($drift);
        self::assertSame(3, $drift->brokenDays, 'остаток 0,01 не погашен — все стыки под подозрением');
    }

    public function testPaymentInOtherCurrencyIsNotAddedAndMarksDay(): void
    {
        $day = self::day(0, 0, [100]);
        \assert(\is_array($day['total']));
        $day['total']['payments'][] = ['currency_code' => 'CNY', 'value' => 100];

        $c = OzonPayoutHistory::build('cab', ['2026-12-01' => $day]);

        self::assertNotNull($c);
        self::assertSame([10000], array_map(static fn ($p): int => $p->amountMinor, $c->payouts), 'только валюта остатка');
        self::assertSame(1, $c->brokenDays);
    }

    public function testOnePayoutGivesNoForecastAndBadDaysAreSkipped(): void
    {
        $c = OzonPayoutHistory::build('cab', [
            '2026-12-01' => self::day(0, 0, [5]),
            '2026-12-02' => ['total' => ['closing_balance' => null]],
            '2026-12-03' => ['cashflows' => []],
        ]);

        self::assertNotNull($c);
        self::assertSame('2026-12-01', $c->asOf->format('Y-m-d'));
        self::assertNull($c->expectedPayout);
        self::assertNull(OzonPayoutHistory::build('cab', ['2026-12-01' => ['total' => 'x']]));
    }

    /**
     * @param list<float|int> $payments
     *
     * @return array<string, mixed>
     */
    private static function day(float|int $opening, float|int $closing, array $payments): array
    {
        return ['total' => [
            'opening_balance' => ['currency_code' => 'RUB', 'value' => $opening],
            'closing_balance' => ['currency_code' => 'RUB', 'value' => $closing],
            'payments' => array_map(static fn (float|int $v): array => ['currency_code' => 'RUB', 'value' => $v], $payments),
        ]];
    }
}

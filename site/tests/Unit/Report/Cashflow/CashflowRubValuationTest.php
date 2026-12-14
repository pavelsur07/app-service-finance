<?php

declare(strict_types=1);

namespace App\Tests\Unit\Report\Cashflow;

use App\Cash\Application\DTO\FxRateTable;
use App\Cash\Application\DTO\RubValuedTransferLeg;
use App\Report\Cashflow\CashflowRubValuation;
use App\Report\Exception\FxRateMissingException;
use PHPUnit\Framework\TestCase;

/**
 * Правила пересчёта отчёта ДДС в рубли — `docs/tasks/cashflow-report-rub/plan.md`, правила 2–5 и 7.
 */
final class CashflowRubValuationTest extends TestCase
{
    private const TRANSFER_LEG = '0193b0a0-0000-7000-8000-000000000001';
    private const PLAIN = '0193b0a0-0000-7000-8000-000000000002';

    public function testRubleAmountIsKeptAsIs(): void
    {
        self::assertSame('1500.10', $this->valuation()->flow(self::PLAIN, '1500.10', 'RUB', new \DateTimeImmutable('2019-01-01')));
    }

    public function testForeignFlowIsConvertedAtTheRateInForceOnItsDate(): void
    {
        $valuation = $this->valuation();

        // Воскресенье 13.12: действует субботний курс 82,7937.
        self::assertSame('828.76', $valuation->flow(self::PLAIN, '10.01', 'USD', new \DateTimeImmutable('2026-12-13 15:40:00')));
        self::assertSame('825.83', $valuation->flow(self::PLAIN, '10.01', 'USD', new \DateTimeImmutable('2026-12-11')));
    }

    public function testConversionRoundsHalfUpToKopecks(): void
    {
        $valuation = $this->valuation();

        // 0,05 × 82,5 = 4,125 — ровно половина копейки.
        self::assertSame('4.13', $valuation->onDate('0.05', 'USD', new \DateTimeImmutable('2026-12-11')));
        self::assertSame('-4.13', $valuation->onDate('-0.05', 'USD', new \DateTimeImmutable('2026-12-11')));
        self::assertSame('4.12', $valuation->onDate('0.0499', 'USD', new \DateTimeImmutable('2026-12-11')));
    }

    public function testZeroAmountNeedsNoRate(): void
    {
        self::assertSame('0.00', $this->valuation()->onDate('0.00', 'BTC', new \DateTimeImmutable('2026-12-11')));
        self::assertSame('0.00', $this->valuation()->flow(self::PLAIN, '0', 'USD', new \DateTimeImmutable('2020-01-01')));
    }

    public function testMissingRateIsReportedWithCurrencyAndDate(): void
    {
        try {
            $this->valuation()->flow(self::PLAIN, '10.00', 'USD', new \DateTimeImmutable('2026-12-10 09:00:00'));
            self::fail('Курса на 10.12 в таблице нет: более поздний подставлять нельзя.');
        } catch (FxRateMissingException $e) {
            self::assertSame('USD', $e->currency);
            self::assertSame('2026-12-10', $e->date->format('Y-m-d'));
        }

        $this->expectException(FxRateMissingException::class);
        $this->valuation()->onDate('1.00', 'BTC', new \DateTimeImmutable('2026-12-12'));
    }

    public function testTransferLegIsValuedByThePairedRubleLegNotByTheCbrRate(): void
    {
        // Куплено 100 USD за 8 300 ₽ при курсе ЦБ 82,7937: нога стоит ровно 8 300 ₽, пара даёт ноль.
        self::assertSame('8300.00', $this->valuation()->flow(self::TRANSFER_LEG, '100.00', 'USD', new \DateTimeImmutable('2026-12-12')));
    }

    public function testTransferLegNeedsNoCbrRate(): void
    {
        self::assertSame('8300.00', $this->valuation()->flow(self::TRANSFER_LEG, '100.00', 'USD', new \DateTimeImmutable('2019-01-01')));
    }

    public function testSplitOfATransferLegTakesItsShareOfThePairedRubleLeg(): void
    {
        $valuation = $this->valuation();

        self::assertSame('2490.00', $valuation->flow(self::TRANSFER_LEG, '30.00', 'USD', new \DateTimeImmutable('2026-12-12')));
        self::assertSame('5810.00', $valuation->flow(self::TRANSFER_LEG, '70.00', 'USD', new \DateTimeImmutable('2026-12-12')));
    }

    public function testRateInForceIsExposed(): void
    {
        self::assertSame('82.7937', $this->valuation()->rate('USD', new \DateTimeImmutable('2026-12-14')));
        self::assertSame('1', $this->valuation()->rate('RUB', new \DateTimeImmutable('2026-12-14')));
        // Курс из базы приходит с хвостовыми нулями (numeric(18, 8)) — на страницу идёт без них.
        $stored = new CashflowRubValuation(new FxRateTable(['USD' => ['2026-12-11' => '85.00000000'], 'KZT' => ['2026-12-11' => '0.17750500']]), []);
        self::assertSame('85', $stored->rate('USD', new \DateTimeImmutable('2026-12-11')));
        self::assertSame('0.177505', $stored->rate('KZT', new \DateTimeImmutable('2026-12-11')));
        // Дата, которой установлен действующий курс: в понедельник 14.12 действует субботний курс от 12.12.
        self::assertSame('2026-12-12', $this->valuation()->rateDate('USD', new \DateTimeImmutable('2026-12-14')));
        self::assertNull($this->valuation()->rateDate('RUB', new \DateTimeImmutable('2026-12-14')));
    }

    private function valuation(): CashflowRubValuation
    {
        return new CashflowRubValuation(
            new FxRateTable(['USD' => ['2026-12-11' => '82.5', '2026-12-12' => '82.7937']]),
            [new RubValuedTransferLeg(self::TRANSFER_LEG, '100.00', '8300.00')],
        );
    }
}

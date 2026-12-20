<?php

declare(strict_types=1);

namespace App\Tests\Unit\Cash\Service\PaymentPlan;

use App\Cash\Application\Service\PaymentPlan\MonthCoverage;
use App\Cash\Application\Service\PaymentPlan\MonthPatterns;
use PHPUnit\Framework\TestCase;

final class MonthPatternsTest extends TestCase
{
    /** @param list<string> $amounts
     * @return list<array<string,string>>
     */
    private function rows(array $amounts, int $day = 5, string $type = 'OUTFLOW', string $currency = 'RUB'): array
    {
        $rows = [];
        foreach ($amounts as $index => $amount) {
            $date = sprintf('2026-%02d-%02d', 7 + $index, $day);
            $rows[] = compact('amount', 'type', 'currency', 'date') + ['category' => 'a', 'counterparty' => 'b', 'account' => 'c'];
        }

        return $rows;
    }

    /** @param list<array<string,string>> $rows
     * @return list<array<string,mixed>>
     */
    private function analyze(array $rows, string $month = '2027-01-01'): array
    {
        return (new MonthPatterns())->suggest($rows, new \DateTimeImmutable('2027-01-01'), new \DateTimeImmutable($month));
    }

    public function testTypicalAmountAndStableChange(): void
    {
        $a = $this->analyze($this->rows(['28000', '31000', '29000', '32000', '30000', '95000']))[0];
        self::assertSame('30500.00', $a['amount']);
        self::assertTrue($a['outlier']);
        self::assertFalse($a['selected']);
        $b = $this->analyze($this->rows(['100', '100', '100', '120', '120', '120']))[0];
        self::assertSame('120.00', $b['amount']);
        self::assertSame('medium', $b['confidence']);
        self::assertSame('1.01', $this->analyze($this->rows(['1.00', '1.01', '1.00', '1.01']))[0]['amount']);
    }

    public function testCurrencyDirectionAndTwoMonthlyPayments(): void
    {
        $stable = array_fill(0, 6, '100.00');
        $items = $this->analyze([...$this->rows($stable), ...$this->rows($stable, 20), ...$this->rows($stable, 7, 'INFLOW', 'USD')]);
        self::assertSame(['2027-01-05', '2027-01-07', '2027-01-20'], array_column($items, 'date'));
        self::assertSame([true, false, true], array_column($items, 'selected'));
        self::assertCount(3, array_unique(array_column($items, 'key')));
        self::assertSame('2027-02-28', $this->analyze($this->rows($stable, 30), '2027-02-01')[0]['date']);
    }

    public function testWeeklyAndOneOff(): void
    {
        $rows = [];
        for ($d = new \DateTimeImmutable('2026-07-06'); '2026' === $d->format('Y'); $d = $d->modify('+1 week')) {
            $rows[] = ['date' => $d->format('Y-m-d')] + $this->rows(['100'])[0];
        }
        self::assertSame(['2027-01-04', '2027-01-11', '2027-01-18', '2027-01-25'], array_column($this->analyze($rows), 'date'));
        $one = $this->analyze([['date' => '2026-12-15'] + $rows[0]])[0];
        self::assertSame('once', $one['frequency']);
        self::assertFalse($one['selected']);
        self::assertSame([], $this->analyze([$rows[0]]));
        self::assertTrue($this->analyze($this->rows(['100', '100', '100', '100']))[0]['stale']);
    }

    public function testManualPlanWithoutParty(): void
    {
        $coverage = new MonthCoverage();
        $row = $this->analyze($this->rows(array_fill(0, 6, '100')))[0];
        $coverage->add(['counterparty' => null, 'purpose' => 'Офис', 'status' => 'PLANNED', 'key' => null] + $row);
        self::assertNotNull($coverage->conflict($row, $row['date']));
        self::assertNotNull($coverage->conflict(['counterparty' => null, 'purpose' => 'Аренда офиса по договору'] + $row, $row['date']));
        $other = new MonthCoverage();
        $other->add(['counterparty' => 'other', 'status' => 'PLANNED', 'key' => null] + $row);
        self::assertNull($other->conflict($row, $row['date']));
    }

    public function testExtraPaymentRequiresReview(): void
    {
        $rows = $this->rows(array_fill(0, 6, '100'));
        $rows[] = ['date' => '2026-12-19', 'amount' => '400'] + $rows[0];
        $items = $this->analyze($rows);
        self::assertSame(['monthly', 'once'], array_column($items, 'frequency'));
        self::assertSame('medium', $items[0]['confidence']);
        self::assertFalse($items[0]['selected']);
        self::assertSame('400.00', $items[1]['amount']);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Report\Cashflow;

use App\Cash\Application\DTO\CashflowCategoryNode;
use App\Cash\Application\DTO\CashflowReportRow;
use App\Cash\Application\DTO\FxRateTable;
use App\Cash\Application\DTO\MoneyAccountOpeningBalance;
use App\Cash\Application\DTO\RubValuedTransferLeg;
use App\Cash\Enum\FiatCurrency;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashflowFlowKind;
use App\Cash\Facade\CashFacade;
use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Company\Repository\ProjectDirectionRepository;
use App\Report\Cashflow\CashflowReportBuilder;
use App\Report\Cashflow\CashflowReportParams;
use App\Tests\Support\Mock\MocksFinalClasses;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

/**
 * Вид отчёта ДДС «в рублях»: правила пересчёта — `docs/tasks/cashflow-report-rub/plan.md`.
 *
 * Общий сценарий: рублёвый счёт 1 000 ₽ и долларовая карта 100 $ на 01.01.2026; курс доллара
 * 80 → 82 (10.01) → 85 (31.01) → 86 (01.02) → 90 (20.02).
 */
final class CashflowReportBuilderRubViewTest extends TestCase
{
    use MocksFinalClasses;

    private const RATES = ['USD' => ['2025-12-31' => '80', '2026-01-10' => '82', '2026-01-31' => '85', '2026-02-01' => '86', '2026-02-20' => '90']];

    private CashflowCategoryNode $sales;
    private CashflowCategoryNode $transferOut;
    private CashflowCategoryNode $transferIn;

    /** @var list<array{list<string>, string, string}> запрошенные курсы: валюты, с, по */
    private array $askedRates = [];

    protected function setUp(): void
    {
        $this->sales = new CashflowCategoryNode(Uuid::uuid4()->toString(), 'Выручка', 1, null, CashflowFlowKind::OPERATING, null, []);
        $this->transferOut = new CashflowCategoryNode(Uuid::uuid4()->toString(), 'Перевод: списание', 1, null, CashflowFlowKind::TECHNICAL, null, []);
        $this->transferIn = new CashflowCategoryNode(Uuid::uuid4()->toString(), 'Перевод: зачисление', 1, null, CashflowFlowKind::TECHNICAL, null, []);
    }

    public function testFlowsBalancesAndFxDifferenceAreInRublesAndEachPeriodAddsUp(): void
    {
        $rows = [
            $this->row($this->sales, CashDirection::INFLOW, '10.00', 'USD', '2026-01-10'),
            $this->row($this->sales, CashDirection::OUTFLOW, '200.00', 'RUB', '2026-01-15'),
            $this->row($this->sales, CashDirection::OUTFLOW, '50.00', 'USD', '2026-02-20'),
        ];
        $facade = $this->facade([$rows], [$this->account('Расчётный', 'RUB', '1000.00'), $this->account('Карта', 'USD', '100.00')], [
            $this->account('Расчётный', 'RUB', '800.00'),
            $this->account('Карта', 'USD', '60.00'),
            $this->account('Евро-кошелёк', 'EUR', '0.00'),
        ]);

        $payload = $this->build($facade, 'month', '2026-01-01', '2026-02-28');

        self::assertSame(['RUB'], $payload['visibleCurrencies']);
        self::assertTrue($payload['rubSwitch']);
        self::assertNull($payload['rubUnavailable']);
        // Январь: 1 000 + 100 $ × 80 = 9 000; потоки 10 $ × 82 − 200 = 620; конец 800 + 110 $ × 85 = 10 150.
        // Февраль: начало — конец января (курс 31.01, а не 01.02); потоки −50 $ × 90; конец 800 + 60 $ × 90 = 6 200.
        self::assertSame(['RUB' => [9000.0, 10150.0]], $payload['openings']);
        self::assertSame(['RUB' => [10150.0, 6200.0]], $payload['closings']);
        self::assertSame(['RUB' => [620.0, -4500.0]], $payload['categoryTotals'][$this->sales->id]['totals']);
        self::assertSame(['RUB' => [620.0, -4500.0]], $payload['tree'][0]['totals']);
        // Переоценка остатка и потоков: 100 $ × (85 − 80) + 10 $ × (85 − 82) = 530; 110 $ × (90 − 85) = 550.
        self::assertSame([530.0, 550.0], $payload['rub']['fxDifference']);
        foreach ([0, 1] as $period) {
            self::assertSame(
                $payload['closings']['RUB'][$period],
                $payload['openings']['RUB'][$period] + $payload['categoryTotals'][$this->sales->id]['totals']['RUB'][$period] + $payload['rub']['fxDifference'][$period],
            );
        }

        // Курсы запрошены одним вызовом — со дня перед началом периода: по нему оценивается входящий остаток.
        self::assertSame([[['USD'], '2025-12-31', '2026-02-28']], $this->askedRates);
        // Счёт с нулевым остатком в блок не попадает.
        self::assertSame([
            ['name' => 'Расчётный', 'currency' => 'RUB', 'balance' => '800.00', 'rate' => '1', 'rateDate' => null, 'rub' => '800.00'],
            ['name' => 'Карта', 'currency' => 'USD', 'balance' => '60.00', 'rate' => '90', 'rateDate' => '2026-02-20', 'rub' => '5400.00'],
        ], $payload['rub']['accounts']);
        self::assertSame(
            ['transfersNet' => '0.00', 'closing' => '6200.00', 'accountsTotal' => '6200.00', 'discrepancy' => '0.00'],
            $payload['rub']['control'],
        );
    }

    public function testCrossCurrencyTransferNetsToZeroAndItsDeviationFromCbrRateGoesToFxDifference(): void
    {
        // 10.01 куплено 100 $ за 8 300 ₽ при курсе ЦБ 82.
        $usdLeg = $this->row($this->transferIn, CashDirection::INFLOW, '100.00', 'USD', '2026-01-10');
        $rows = [$this->row($this->transferOut, CashDirection::OUTFLOW, '8300.00', 'RUB', '2026-01-10'), $usdLeg];
        $facade = $this->facade(
            [$rows],
            [$this->account('Расчётный', 'RUB', '10000.00'), $this->account('Карта', 'USD', '0.00')],
            [$this->account('Расчётный', 'RUB', '1700.00'), $this->account('Карта', 'USD', '100.00')],
            [new RubValuedTransferLeg($usdLeg->transactionId, '100.00', '8300.00')],
        );

        $payload = $this->build($facade, 'day', '2026-01-10', '2026-01-10');

        self::assertSame(['RUB' => [-8300.0]], $payload['categoryTotals'][$this->transferOut->id]['totals']);
        self::assertSame(['RUB' => [8300.0]], $payload['categoryTotals'][$this->transferIn->id]['totals']);
        self::assertSame('0.00', $payload['rub']['control']['transfersNet']);
        self::assertSame(['RUB' => [10000.0]], $payload['openings']);
        // 1 700 ₽ + 100 $ × 82 = 9 900: доллары куплены на 100 ₽ дороже курса ЦБ.
        self::assertSame(['RUB' => [9900.0]], $payload['closings']);
        self::assertSame([-100.0], $payload['rub']['fxDifference']);
    }

    public function testManualPairWithoutTransferAggregateIsValuedAtCbrRateAndDoesNotNetToZero(): void
    {
        $rows = [
            $this->row($this->transferOut, CashDirection::OUTFLOW, '8300.00', 'RUB', '2026-01-10'),
            $this->row($this->transferIn, CashDirection::INFLOW, '100.00', 'USD', '2026-01-10'),
        ];
        $facade = $this->facade(
            [$rows],
            [$this->account('Расчётный', 'RUB', '10000.00'), $this->account('Карта', 'USD', '0.00')],
            [$this->account('Расчётный', 'RUB', '1700.00'), $this->account('Карта', 'USD', '100.00')],
        );

        $payload = $this->build($facade, 'day', '2026-01-10', '2026-01-10');

        self::assertSame(['RUB' => [8200.0]], $payload['categoryTotals'][$this->transferIn->id]['totals']);
        self::assertSame('-100.00', $payload['rub']['control']['transfersNet']);
        self::assertSame([0.0], $payload['rub']['fxDifference']);
    }

    public function testOperationWithoutCategoryShowsUpAsDiscrepancyWithAccountBalances(): void
    {
        $rows = [
            $this->row($this->sales, CashDirection::INFLOW, '10.00', 'USD', '2026-01-10'),
            // Операция без статьи: в потоки не входит, а остаток счёта меняет.
            new CashflowReportRow(null, null, null, null, CashDirection::INFLOW, null, 'USD', new \DateTimeImmutable('2026-01-12'), Uuid::uuid4()->toString()),
        ];
        $facade = $this->facade(
            [$rows],
            [$this->account('Карта', 'USD', '100.00')],
            [$this->account('Карта', 'USD', '115.00')],
        );

        $payload = $this->build($facade, 'month', '2026-01-01', '2026-01-31');

        // Расчётное сальдо 110 $ × 85 = 9 350; на счёте 115 $ × 85 = 9 775.
        self::assertSame(['RUB' => [9350.0]], $payload['closings']);
        self::assertSame(
            ['transfersNet' => '0.00', 'closing' => '9350.00', 'accountsTotal' => '9775.00', 'discrepancy' => '-425.00'],
            $payload['rub']['control'],
        );
    }

    public function testAccountsTotalIsRoundedPerCurrencyLikeTheClosingBalance(): void
    {
        // Два счёта по 0,05 $ при курсе 82,5: по отдельности 4,13 + 4,13 = 8,26, вместе 0,10 $ × 82,5 = 8,25.
        $accounts = [$this->account('Карта 1', 'USD', '0.05'), $this->account('Карта 2', 'USD', '0.05')];
        $facade = $this->facade([[]], $accounts, $accounts, rates: ['USD' => ['2025-12-31' => '82.5']]);

        $payload = $this->build($facade, 'day', '2026-01-10', '2026-01-10');

        self::assertSame(['4.13', '4.13'], array_column($payload['rub']['accounts'], 'rub'));
        self::assertSame(
            ['transfersNet' => '0.00', 'closing' => '8.25', 'accountsTotal' => '8.25', 'discrepancy' => '0.00'],
            $payload['rub']['control'],
        );
    }

    public function testFiltersNarrowFlowsButNotBalancesAndFxDifference(): void
    {
        $centerId = '11111111-1111-4111-8111-111111111111';
        $filtered = [$this->row($this->sales, CashDirection::INFLOW, '10.00', 'USD', '2026-01-10')];
        $companyRows = [...$filtered, $this->row($this->sales, CashDirection::OUTFLOW, '200.00', 'RUB', '2026-01-15')];
        $facade = $this->facade(
            [$filtered, $companyRows],
            [$this->account('Расчётный', 'RUB', '1000.00'), $this->account('Карта', 'USD', '100.00')],
            [$this->account('Расчётный', 'RUB', '800.00'), $this->account('Карта', 'USD', '110.00')],
        );

        $payload = $this->build($facade, 'month', '2026-01-01', '2026-01-31', responsibilityCenterIds: [$centerId]);

        self::assertSame(['RUB' => [820.0]], $payload['categoryTotals'][$this->sales->id]['totals']);
        self::assertSame(['RUB' => [9000.0]], $payload['openings']);
        self::assertSame(['RUB' => [10150.0]], $payload['closings']);
        self::assertSame([530.0], $payload['rub']['fxDifference']);
        self::assertSame('0.00', $payload['rub']['control']['discrepancy']);
    }

    public function testFirstPeriodOpensAtTheRateOfTheDayBeforeReportStartNotBeforeCalendarPeriod(): void
    {
        // Отчёт с 15.01 по месяцам: входящий остаток — на 15.01, курс — на 14.01 (82), а не на 31.12 (80).
        $facade = $this->facade([[]], [$this->account('Карта', 'USD', '100.00')], [$this->account('Карта', 'USD', '100.00')]);

        $payload = $this->build($facade, 'month', '2026-01-15', '2026-01-31');

        self::assertSame(['RUB' => [8200.0]], $payload['openings']);
        self::assertSame([[['USD'], '2026-01-14', '2026-01-31']], $this->askedRates);
    }

    public function testMissingRateFallsBackToCurrenciesViewWithTheReason(): void
    {
        $rows = [$this->row($this->sales, CashDirection::INFLOW, '10.00', 'USD', '2026-01-10')];
        // Остатки на конец не запрашиваются: пересчёт останавливается на первой сумме без курса.
        $facade = $this->facade([$rows], [$this->account('Карта', 'USD', '100.00')], null, rates: []);

        $payload = $this->build($facade, 'day', '2026-01-10', '2026-01-10');

        self::assertNull($payload['rub']);
        self::assertTrue($payload['rubSwitch']);
        self::assertSame('USD', $payload['rubUnavailable']['currency']);
        self::assertSame('2026-01-10', $payload['rubUnavailable']['date']->format('Y-m-d'));
        // Вид «по валютам» — как без пересчёта.
        self::assertSame(['USD'], $payload['visibleCurrencies']);
        self::assertSame(['USD' => [100.0]], $payload['openings']);
        self::assertSame(['USD' => [110.0]], $payload['closings']);
        self::assertSame(['USD' => [10.0]], $payload['categoryTotals'][$this->sales->id]['totals']);
    }

    public function testCurrenciesViewIsNotConvertedButOffersTheSwitch(): void
    {
        $rows = [$this->row($this->sales, CashDirection::INFLOW, '10.00', 'USD', '2026-01-10')];
        $facade = $this->facade([$rows], [$this->account('Карта', 'USD', '100.00')], null);

        $payload = $this->build($facade, 'day', '2026-01-10', '2026-01-10', inRub: false);

        self::assertNull($payload['rub']);
        self::assertNull($payload['rubUnavailable']);
        self::assertTrue($payload['rubSwitch']);
        self::assertSame(['USD' => [110.0]], $payload['closings']);
        self::assertSame([], $this->askedRates);
    }

    public function testRubleOnlyCompanyGetsNoSwitchAndNoConversion(): void
    {
        $rows = [$this->row($this->sales, CashDirection::INFLOW, '10.00', 'RUB', '2026-01-10')];
        // Пустой валютный счёт без операций отчёт в рублях не включает.
        $facade = $this->facade([$rows], [$this->account('Расчётный', 'RUB', '100.00'), $this->account('Евро-кошелёк', 'EUR', '0.00')], null);

        $payload = $this->build($facade, 'day', '2026-01-10', '2026-01-10');

        self::assertNull($payload['rub']);
        self::assertNull($payload['rubUnavailable']);
        self::assertFalse($payload['rubSwitch']);
        self::assertSame(['RUB'], $payload['visibleCurrencies']);
        self::assertSame(['RUB' => [110.0], 'EUR' => [0.0]], $payload['closings']);
        self::assertSame([], $this->askedRates);
    }

    public function testDashboardReconciliationStaysInItsCurrency(): void
    {
        $rows = [$this->row($this->sales, CashDirection::INFLOW, '10.00', 'USD', '2026-01-10')];
        $facade = $this->facade([$rows, $rows], [$this->account('Карта', 'USD', '100.00')], null);
        $facade->method('sumGrossTurnoverExcludingTransfers')->willReturn(['inflow' => '10.00', 'outflow' => '0.00']);

        $payload = $this->builder($facade)->build(new CashflowReportParams(
            $this->company(),
            'day',
            new \DateTimeImmutable('2026-01-10'),
            new \DateTimeImmutable('2026-01-10'),
            dashboardActivity: 'all',
            dashboardCurrency: FiatCurrency::USD,
            inRub: true,
        ));

        self::assertNull($payload['rub']);
        self::assertFalse($payload['rubSwitch']);
        self::assertSame(['USD' => [110.0]], $payload['closings']);
        self::assertSame([], $this->askedRates);
    }

    /**
     * @param list<string>|null $responsibilityCenterIds
     *
     * @return array<string, mixed>
     */
    private function build(MockObject $facade, string $group, string $from, string $to, bool $inRub = true, ?array $responsibilityCenterIds = null): array
    {
        return $this->builder($facade)->build(new CashflowReportParams(
            $this->company(),
            $group,
            new \DateTimeImmutable($from),
            new \DateTimeImmutable($to),
            responsibilityCenterIds: $responsibilityCenterIds,
            inRub: $inRub,
        ));
    }

    /**
     * @param list<list<CashflowReportRow>> $rowsPerCall по вызову listCashflowReportRows
     * @param list<MoneyAccountOpeningBalance> $openings остатки счетов на начало отчёта
     * @param list<MoneyAccountOpeningBalance>|null $closings остатки счетов на конец отчёта; null — не запрашиваются
     * @param list<RubValuedTransferLeg> $transferLegs
     * @param array<string, array<string, string>> $rates
     */
    private function facade(array $rowsPerCall, array $openings, ?array $closings, array $transferLegs = [], array $rates = self::RATES): MockObject
    {
        $facade = $this->createFinalMock(CashFacade::class);
        $facade->method('getCashflowCategoryTree')->willReturn([$this->sales, $this->transferOut, $this->transferIn]);
        $facade->expects(self::exactly(\count($rowsPerCall)))
            ->method('listCashflowReportRows')
            ->willReturnCallback(static function () use (&$rowsPerCall): array {
                return array_shift($rowsPerCall) ?? [];
            });
        $balances = null === $closings ? [$openings] : [$openings, $closings];
        $facade->expects(self::exactly(\count($balances)))
            ->method('getReportOpeningBalances')
            ->willReturnCallback(static function () use (&$balances): array {
                return array_shift($balances) ?? [];
            });
        $facade->method('getFxRateTable')
            ->willReturnCallback(function (array $currencies, \DateTimeImmutable $from, \DateTimeImmutable $to) use ($rates): FxRateTable {
                $this->askedRates[] = [array_values(array_map(strval(...), $currencies)), $from->format('Y-m-d'), $to->format('Y-m-d')];

                return new FxRateTable($rates);
            });
        $facade->method('listRubValuedTransferLegs')->willReturn($transferLegs);

        return $facade;
    }

    private function builder(MockObject $facade): CashflowReportBuilder
    {
        return new CashflowReportBuilder(
            self::asInstanceOf($facade, CashFacade::class),
            $this->createStub(ProjectDirectionRepository::class),
        );
    }

    private function company(): Company
    {
        $user = new User(Uuid::uuid4()->toString());
        $user->setEmail('cashflow-rub@example.com');
        $user->setPassword('pass');

        return new Company(Uuid::uuid4()->toString(), $user);
    }

    private function account(string $name, string $currency, string $balance): MoneyAccountOpeningBalance
    {
        return new MoneyAccountOpeningBalance(Uuid::uuid4()->toString(), $currency, $balance, $name);
    }

    private function row(CashflowCategoryNode $category, CashDirection $direction, string $amount, string $currency, string $date): CashflowReportRow
    {
        return new CashflowReportRow($category->id, null, null, null, $direction, $amount, $currency, new \DateTimeImmutable($date.' 12:00:00'), Uuid::uuid4()->toString());
    }
}

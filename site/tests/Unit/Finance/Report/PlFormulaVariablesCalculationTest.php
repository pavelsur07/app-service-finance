<?php

declare(strict_types=1);

namespace App\Tests\Unit\Finance\Report;

use App\Company\Entity\Company;
use App\Company\Entity\ProjectDirection;
use App\Company\Enum\TaxRegime;
use App\Company\Enum\VatMode;
use App\Company\Facade\CompanyTaxProfileFacadeInterface;
use App\Company\Facade\DTO\CompanyTaxProfileDTO;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLCategoryType;
use App\Finance\Enum\PLValueFormat;
use App\Finance\Facts\FactsProviderInterface;
use App\Finance\Facts\InMemoryFactsProvider;
use App\Finance\Report\PlFormulaVariables;
use App\Finance\Report\PlReportCalculator;
use App\Finance\Report\PlReportPeriod;
use App\Finance\Report\PlReportResult;
use App\Finance\Repository\PLCategoryRepository;
use App\Tests\Builders\Company\CompanyBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

/**
 * Переменные налоговых ставок VAT_RATE / TAX_RATE в формулах статей ОПиУ.
 */
final class PlFormulaVariablesCalculationTest extends TestCase
{
    public function testSnapshotMonthlyRatesAndDisplayedDifference(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $tree = $this->tree($company, false);
        $tree[] = $this->category($company, 'ZERO', 'Коэффициент', PLCategoryType::KPI, 'SAFE_DIV(REV,0)');
        $profile = static fn (\DateTimeImmutable $day) => new CompanyTaxProfileDTO(TaxRegime::USN, VatMode::EXEMPT, null, '01' === $day->format('m') ? '5.00' : '6.00');
        $facts = new \App\Finance\Facts\PLSnapshotFacts([
            new \App\Finance\Application\DTO\PLRegisterRow('2026-01-01', $tree[0]->getId(), 'p', null, '100.00', '0.00'),
            new \App\Finance\Application\DTO\PLRegisterRow('2026-02-01', $tree[0]->getId(), 'p', null, '200.00', '0.00'),
        ]);
        $calc = new PlReportCalculator($this->createMock(PLCategoryRepository::class), $facts, variables: new PlFormulaVariables($this->facade($profile)));
        $report = $calc->withFacts($facts, true)->withTree($tree)->calculate($company, \App\Finance\Application\Service\PLImpact::period('2026-01', '2026-02'));
        self::assertSame(17.0, $this->value($report, 'TAX'));
        self::assertSame(0.0, $this->value($report, 'ZERO'));
        $formatter = new \App\Finance\Engine\ValueFormatter();
        self::assertSame('0.01', $formatter->difference(1.004, 1.006, PLValueFormat::MONEY));
        self::assertSame('-8.0 п. п.', $formatter->difference(0.5, 0.42, PLValueFormat::PERCENT));
    }

    /**
     * @return iterable<string, array{?CompanyTaxProfileDTO, string, float, float}>
     */
    public static function ratesProvider(): iterable
    {
        yield 'общие ставки, 2026 — 22%' => [new CompanyTaxProfileDTO(TaxRegime::OSNO, VatMode::GENERAL, null), '2026-03-01', 22.0, 0.0];
        yield 'общие ставки, 2025 — 20%' => [new CompanyTaxProfileDTO(TaxRegime::OSNO, VatMode::GENERAL, null), '2025-12-01', 20.0, 0.0];
        yield 'УСН 5% и налог 6%' => [new CompanyTaxProfileDTO(TaxRegime::USN, VatMode::USN_5, null, '6.00'), '2026-03-01', 5.0, 6.0];
        yield 'АУСН 8%, без НДС' => [new CompanyTaxProfileDTO(TaxRegime::AUSN, VatMode::EXEMPT, null, '8.00'), '2026-03-01', 0.0, 8.0];
        yield 'профиль не выбран' => [null, '2026-03-01', 0.0, 0.0];
    }

    #[DataProvider('ratesProvider')]
    public function testVariablesTakeRatesFromTaxProfile(?CompanyTaxProfileDTO $profile, string $month, float $vatRate, float $taxRate): void
    {
        $result = $this->calculate(static fn (): ?CompanyTaxProfileDTO => $profile, $month);

        self::assertSame($vatRate, $this->value($result, 'VAT_PCT'));
        self::assertSame($taxRate, $this->value($result, 'TAX_PCT'));
        self::assertSame(1000.0 * $taxRate / 100, $this->value($result, 'TAX'));
        self::assertNotContains('Unknown code `VAT_RATE` in formula of `НДС, %`', $result->warnings);
    }

    public function testMissingRateIsZeroWithWarning(): void
    {
        // Режим есть, ставка налога не задана: НДС известен, налог — 0 с предупреждением.
        $result = $this->calculate(static fn (): CompanyTaxProfileDTO => new CompanyTaxProfileDTO(TaxRegime::USN, VatMode::EXEMPT, null), '2026-03-01');

        self::assertSame(0.0, $this->value($result, 'TAX'));
        self::assertSame(
            ['Переменная TAX_RATE в формуле «Налог»: ставка не задана в налоговом профиле компании, принято 0', 'Переменная TAX_RATE в формуле «Налог, %»: ставка не задана в налоговом профиле компании, принято 0'],
            $result->warnings,
        );
    }

    public function testRateIsTakenOnLastDayOfPeriod(): void
    {
        // 6% до марта 2026, 15% с марта.
        $profiles = static fn (\DateTimeImmutable $date): CompanyTaxProfileDTO => new CompanyTaxProfileDTO(
            TaxRegime::USN,
            VatMode::EXEMPT,
            null,
            $date->format('Y-m') >= '2026-03' ? '15.00' : '6.00',
        );

        self::assertSame(60.0, $this->value($this->calculate($profiles, '2026-02-01'), 'TAX'));
        self::assertSame(150.0, $this->value($this->calculate($profiles, '2026-03-01'), 'TAX'));
    }

    public function testPeriodAcrossRateChangeSumsMoneyRowsByMonth(): void
    {
        // Без НДС до октября 2026, УСН 5% с октября; налог 6% весь год. Выручка — 1000 в каждом месяце.
        $profiles = static fn (\DateTimeImmutable $date): CompanyTaxProfileDTO => new CompanyTaxProfileDTO(
            TaxRegime::USN,
            $date->format('Y-m') >= '2026-10' ? VatMode::USN_5 : VatMode::EXEMPT,
            null,
            '6.00',
        );
        $year = PlReportPeriod::forRange(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-12-31'));
        $quarter3 = PlReportPeriod::forRange(new \DateTimeImmutable('2026-07-01'), new \DateTimeImmutable('2026-09-30'));

        $result = $this->calculate($profiles, $year, withVatAmount: true);

        // 9 месяцев без НДС + 3 месяца по 1000 * 5 / 105 — как сумма месячных колонок, а не 5% на весь год.
        self::assertEqualsWithDelta(3 * 1000 * 5 / 105, $this->value($result, 'VAT'), 1e-9);
        // Статья, зависящая от помесячной, берёт уже сложенное значение.
        self::assertEqualsWithDelta(12000 - 3 * 1000 * 5 / 105, $this->value($result, 'REV_NET'), 1e-9);
        // Процент не складывается: ставка конца периода.
        self::assertSame(5.0, $this->value($result, 'VAT_PCT'));
        // Налог 6% не менялся: помесячная сумма равна расчёту за год целиком.
        self::assertEqualsWithDelta(12000 * 6 / 100, $this->value($result, 'TAX'), 1e-9);

        // Ставка в периоде одна — период считается целиком, как раньше.
        self::assertSame(0.0, $this->value($this->calculate($profiles, $quarter3, withVatAmount: true), 'VAT'));
        self::assertSame(180.0, $this->value($this->calculate($profiles, $quarter3, withVatAmount: true), 'TAX'));
    }

    public function testMoneyRowReadingRateThroughPercentRowIsSummedByMonth(): void
    {
        // Регрессия: TAX_BY_SHARE = REV * TAX_PCT / 100, где TAX_PCT = TAX_RATE. Январь 6%, февраль 15%,
        // выручка 1000 в месяц: 60 + 150 = 210, а не 15% от 2000.
        $profiles = static fn (\DateTimeImmutable $date): CompanyTaxProfileDTO => new CompanyTaxProfileDTO(
            TaxRegime::USN,
            VatMode::EXEMPT,
            null,
            $date->format('Y-m') >= '2026-02' ? '15.00' : '6.00',
        );
        $period = PlReportPeriod::forRange(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-02-28'));

        $result = $this->calculate($profiles, $period, withVatAmount: true);

        self::assertEqualsWithDelta(210.0, $this->value($result, 'TAX_BY_SHARE'), 1e-9);
        self::assertEqualsWithDelta(210.0, $this->value($result, 'TAX'), 1e-9);
        self::assertSame(15.0, $this->value($result, 'TAX_PCT'));
    }

    public function testPrecomputedFactsAreNotSplitByMonth(): void
    {
        // Регрессия: предпросмотр и бюджет передают сумму колонки (withFacts), она не зависит от периода.
        // Помесячное сложение учло бы выручку 1000 двенадцать раз: 9 × 60 + 3 × 150 = 990.
        $profiles = static fn (\DateTimeImmutable $date): CompanyTaxProfileDTO => new CompanyTaxProfileDTO(
            TaxRegime::USN,
            VatMode::EXEMPT,
            null,
            $date->format('Y-m') >= '2026-10' ? '15.00' : '6.00',
        );
        $company = CompanyBuilder::aCompany()->build();
        $repo = $this->createMock(PLCategoryRepository::class);
        $repo->method('findBy')->willReturn($this->tree($company, false));

        $result = (new PlReportCalculator($repo, new InMemoryFactsProvider([]), variables: new PlFormulaVariables($this->facade($profiles))))
            ->withFacts(new InMemoryFactsProvider(['REV' => 1000.0]))
            ->calculate($company, PlReportPeriod::forRange(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-12-31')));

        self::assertSame(150.0, $this->value($result, 'TAX'), 'ставка конца периода, выручка учтена один раз');
    }

    public function testCategoryWithReservedCodeDoesNotShadowVariable(): void
    {
        $result = $this->calculate(
            static fn (): CompanyTaxProfileDTO => new CompanyTaxProfileDTO(TaxRegime::USN, VatMode::EXEMPT, null, '6.00'),
            '2026-03-01',
            withShadowCategory: true,
        );

        self::assertSame(60.0, $this->value($result, 'TAX'));
    }

    public function testCalculatorWithoutVariablesSourceTreatsThemAsUnset(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $repo = $this->createMock(PLCategoryRepository::class);
        $repo->method('findBy')->willReturn($this->tree($company, false));

        $result = (new PlReportCalculator($repo, new InMemoryFactsProvider(['REV' => 1000.0])))
            ->calculate($company, PlReportPeriod::forMonth(new \DateTimeImmutable('2026-03-01')));

        self::assertSame(0.0, $this->value($result, 'TAX'));
        self::assertCount(3, $result->warnings);
    }

    public function testVariablesSurviveWithFacts(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $repo = $this->createMock(PLCategoryRepository::class);
        $repo->method('findBy')->willReturn($this->tree($company, false));
        $profile = new CompanyTaxProfileDTO(TaxRegime::USN, VatMode::EXEMPT, null, '6.00');

        $result = (new PlReportCalculator($repo, new InMemoryFactsProvider([]), variables: new PlFormulaVariables($this->facade(static fn () => $profile))))
            ->withFacts(new InMemoryFactsProvider(['REV' => 1000.0]))
            ->calculate($company, PlReportPeriod::forMonth(new \DateTimeImmutable('2026-03-01')));

        self::assertSame(60.0, $this->value($result, 'TAX'));
    }

    /**
     * @param \Closure(\DateTimeImmutable): ?CompanyTaxProfileDTO $profileOn
     */
    private function calculate(\Closure $profileOn, string|PlReportPeriod $month, bool $withShadowCategory = false, bool $withVatAmount = false): PlReportResult
    {
        $company = CompanyBuilder::aCompany()->build();
        $repo = $this->createMock(PLCategoryRepository::class);
        $tree = $this->tree($company, $withShadowCategory);
        if ($withVatAmount) {
            $tree[] = $this->category($company, 'VAT', 'НДС', PLCategoryType::KPI, 'REV * VAT_RATE / (100 + VAT_RATE)');
            $tree[] = $this->category($company, 'REV_NET', 'Выручка без НДС', PLCategoryType::KPI, 'REV - VAT');
            $tree[] = $this->category($company, 'TAX_BY_SHARE', 'Налог через процент', PLCategoryType::KPI, 'REV * TAX_PCT / 100');
        }
        $repo->method('findBy')->willReturn($tree);

        // Факты зависят от периода, как регистр: выручка 1000 за каждый месяц периода.
        $facts = new class implements FactsProviderInterface {
            public function value(
                Company $company,
                PlReportPeriod $period,
                PLCategory $category,
                ProjectDirection|array|null $projectDirection = null,
                string|array|null $responsibilityCenterId = null,
            ): float {
                $months = 12 * ((int) $period->to->format('Y') - (int) $period->from->format('Y'))
                    + (int) $period->to->format('n') - (int) $period->from->format('n') + 1;

                return match ($category->getCode()) {
                    'REV' => 1000.0 * $months,
                    'TAX_RATE' => 999.0,
                    default => 0.0,
                };
            }
        };

        $calculator = new PlReportCalculator(
            $repo,
            $facts,
            variables: new PlFormulaVariables($this->facade($profileOn)),
        );

        return $calculator->calculate($company, \is_string($month) ? PlReportPeriod::forMonth(new \DateTimeImmutable($month)) : $month);
    }

    /**
     * @return list<PLCategory>
     */
    private function tree(Company $company, bool $withShadowCategory): array
    {
        $tree = [
            $this->category($company, 'REV', 'Выручка', PLCategoryType::LEAF_INPUT, null),
            $this->category($company, 'TAX', 'Налог', PLCategoryType::KPI, 'REV * tax_rate / 100'),
            $this->category($company, 'TAX_PCT', 'Налог, %', PLCategoryType::KPI, 'TAX_RATE'),
            $this->category($company, 'VAT_PCT', 'НДС, %', PLCategoryType::KPI, 'VAT_RATE'),
        ];
        if ($withShadowCategory) {
            $tree[] = $this->category($company, 'TAX_RATE', 'Статья с зарезервированным кодом', PLCategoryType::LEAF_INPUT, null);
        }

        return $tree;
    }

    private function category(Company $company, string $code, string $name, PLCategoryType $type, ?string $formula): PLCategory
    {
        $category = new PLCategory(Uuid::uuid4()->toString(), $company);
        $category->setName($name);
        $category->setCode($code);
        $category->setType($type);
        $category->setFormula($formula);
        if (str_ends_with($code, '_PCT')) {
            $category->setFormat(PLValueFormat::PERCENT);
        }

        return $category;
    }

    private function value(PlReportResult $result, string $code): float
    {
        foreach ($result->rows as $row) {
            if ($row->code === $code) {
                return $row->rawValue;
            }
        }
        self::fail("нет строки $code");
    }

    /**
     * @param \Closure(\DateTimeImmutable): ?CompanyTaxProfileDTO $profileOn
     */
    private function facade(\Closure $profileOn): CompanyTaxProfileFacadeInterface
    {
        return new class($profileOn) implements CompanyTaxProfileFacadeInterface {
            /**
             * @param \Closure(\DateTimeImmutable): ?CompanyTaxProfileDTO $profileOn
             */
            public function __construct(private readonly \Closure $profileOn)
            {
            }

            public function taxProfileOn(string $companyId, \DateTimeImmutable $date): ?CompanyTaxProfileDTO
            {
                return ($this->profileOn)($date);
            }
        };
    }
}

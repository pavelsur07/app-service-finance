<?php

declare(strict_types=1);

namespace App\Finance\Report;

use App\Company\Entity\Company;
use App\Company\Facade\CompanyTaxProfileFacadeInterface;
use App\Report\Cashflow\CashflowReportBuilder;
use App\Report\Cashflow\CashflowReportParams;
use App\Report\Exception\FxRateMissingException;

/**
 * Системные переменные формул статей ОПиУ: действующие налоговые ставки компании, %, и курсовая
 * разница периода, ₽.
 * Имена зарезервированы — статья с таким кодом переменную не перекрывает.
 */
final readonly class PlFormulaVariables
{
    public const VAT_RATE = 'VAT_RATE';
    public const TAX_RATE = 'TAX_RATE';
    public const FX_DIFFERENCE = 'FX_DIFFERENCE';

    /** @var list<string> */
    public const NAMES = [self::VAT_RATE, self::TAX_RATE, self::FX_DIFFERENCE];

    public function __construct(
        private CompanyTaxProfileFacadeInterface $taxProfiles,
        private ?CashflowReportBuilder $cashflowReport = null,
    ) {
    }

    public static function isVariable(string $code): bool
    {
        return \in_array(strtoupper($code), self::NAMES, true);
    }

    /**
     * Ставки на период отчёта; null — ставка не задана (режим не выбран или ставка налога пуста).
     *
     * @return array<string, ?float>
     */
    public function rates(string $companyId, PlReportPeriod $period): array
    {
        // Ставка на последний день периода: для месяца точно (профиль меняется с 1-го числа).
        // Период через смену профиля PlReportCalculator для денежных статей считает помесячно.
        $profile = $this->taxProfiles->taxProfileOn($companyId, $period->to);

        return [
            self::VAT_RATE => null === $profile ? null : (float) $profile->vatMode->ratePercentOn($period->to),
            self::TAX_RATE => null === $profile?->taxRatePercent ? null : (float) $profile->taxRatePercent,
        ];
    }

    /**
     * Курсовая разница периодов внутри `$from`–`$to` — строка «Курсовая разница» отчёта ДДС в рублях за
     * этот диапазон, по компании в целом; 0 — иностранной валюты нет. Отчёт строится один на диапазон,
     * при первом обращении: колонок у ОПиУ может быть несколько сотен.
     *
     * @param bool $byDay периоды начинаются и кончаются не на границе месяца (дни, недели)
     *
     * @return \Closure(PlReportPeriod): float бросает FxRateMissingException, если нет курса ЦБ
     */
    public function fxDifferences(Company $company, \DateTimeImmutable $from, \DateTimeImmutable $to, bool $byDay = false): \Closure
    {
        $report = null;

        return function (PlReportPeriod $period) use ($company, $from, $to, $byDay, &$report): float {
            $report ??= $this->cashflowReport?->build(new CashflowReportParams(
                company: $company,
                group: $byDay ? 'day' : 'month',
                from: $from->setTime(0, 0),
                to: $to->setTime(0, 0),
                inRub: true,
            ));
            if (null !== ($report['rubUnavailable'] ?? null)) {
                throw new FxRateMissingException($report['rubUnavailable']['currency'], $report['rubUnavailable']['date']);
            }

            $sum = 0.0;
            foreach ($report['periods'] ?? [] as $index => $column) {
                if ($column['end'] >= $period->from && $column['end'] <= $period->to) {
                    $sum += $report['rub']['fxDifference'][$index] ?? 0.0;
                }
            }

            return round($sum, 2);
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Finance\Report;

use App\Company\Entity\Company;
use App\Company\Facade\CompanyTaxProfileFacadeInterface;
use App\Report\Cashflow\CashflowReportBuilder;
use App\Report\Cashflow\CashflowReportParams;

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
     * Курсовая разница периода — строка «Курсовая разница» отчёта ДДС в рублях, по компании в целом.
     * 0 — иностранной валюты нет; null — нет курса ЦБ.
     */
    public function fxDifference(Company $company, PlReportPeriod $period): ?float
    {
        // ponytail: отчёт ДДС строится на каждый период ОПиУ; группировка по дням за год — 365 отчётов,
        // тогда считать разницу одним отчётом на все колонки.
        $report = $this->cashflowReport?->build(new CashflowReportParams(
            company: $company,
            group: 'month',
            from: $period->from->setTime(0, 0),
            to: $period->to->setTime(0, 0),
            inRub: true,
        ));
        if (null === $report || null !== $report['rubUnavailable']) {
            return null;
        }

        return round(array_sum($report['rub']['fxDifference'] ?? []), 2);
    }
}

<?php

declare(strict_types=1);

namespace App\Company\Facade;

/**
 * Ставка НДС компании по месяцам периода: профиль на первый день месяца в периоде. Профиль меняется
 * с начала месяца, общая ставка — с 1 января, поэтому месяц — достаточная гранулярность.
 *
 * Месяцы до 2019 года и дальше года вперёд не отдаются: операций там нет, а дата с недописанным годом
 * из поля формы (`0202-12-01`) дала бы запрос профиля на каждый из тысяч месяцев.
 */
final readonly class VatRatesByMonth
{
    public function __construct(private CompanyTaxProfileFacadeInterface $taxProfiles)
    {
    }

    /** @return array<string, int> Y-m => ставка, %; 0 — без НДС или режим не задан */
    public function rates(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $from = max($from, new \DateTimeImmutable('2019-01-01'));
        $to = min($to, new \DateTimeImmutable('+1 year'));
        $rates = [];
        for ($day = $from; $day <= $to; $day = $day->modify('first day of next month')) {
            $rates[$day->format('Y-m')] = $this->taxProfiles->taxProfileOn($companyId, $day)?->vatMode->ratePercentOn($day) ?? 0;
        }

        return $rates;
    }
}

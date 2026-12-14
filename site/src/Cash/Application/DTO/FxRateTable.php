<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

use App\Cash\Enum\FiatCurrency;

/**
 * Курсы ЦБ РФ для пересчёта в рубли: рублей за единицу валюты.
 */
final readonly class FxRateTable
{
    /**
     * @param array<string, array<string, string>> $rates валюта → [`Y-m-d` → курс], по возрастанию даты
     */
    public function __construct(private array $rates)
    {
    }

    /**
     * Курс, действующий на дату: последний установленный не позже неё — в выходные и праздники
     * ЦБ курс не устанавливает, а позже последнего известного действует он же.
     * `null` — курса нет: валюта без курса ЦБ или дата раньше первого курса в таблице.
     */
    public function rateOn(string $currency, \DateTimeImmutable $date): ?string
    {
        if (FiatCurrency::RUB->value === $currency) {
            return '1';
        }

        $day = $date->format('Y-m-d');
        $rate = null;
        // ponytail: линейный проход по курсам периода (сотни строк); двоичный поиск — если отчёт по дням за годы станет медленным.
        foreach ($this->rates[$currency] ?? [] as $rateDate => $value) {
            if ($rateDate > $day) {
                break;
            }
            $rate = $value;
        }

        return $rate;
    }
}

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
        $rateDate = $this->rateDateOn($currency, $date);

        return null === $rateDate ? null : $this->rates[$currency][$rateDate];
    }

    /**
     * День (`Y-m-d`), которым установлен курс, действующий на дату: по нему видно, что курс устарел.
     * `null` — курса нет; рублю курс не устанавливается.
     */
    public function rateDateOn(string $currency, \DateTimeImmutable $date): ?string
    {
        $day = $date->format('Y-m-d');
        $inForce = null;
        // ponytail: линейный проход по курсам периода (сотни строк); двоичный поиск — если отчёт по дням за годы станет медленным.
        foreach (array_keys($this->rates[$currency] ?? []) as $rateDate) {
            if ($rateDate > $day) {
                break;
            }
            $inForce = $rateDate;
        }

        return $inForce;
    }
}

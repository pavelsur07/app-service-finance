<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Domain;

use Webmozart\Assert\Assert;

/**
 * Раскладка количества месяца по дням без дробей: день `i` (с нуля) из `N` получает
 * `floor((i+1)·Q/N) − floor(i·Q/N)`. Сумма дней всегда равна `Q`, дни отличаются не больше чем на 1.
 */
final class MonthSpread
{
    /**
     * @return list<int> количество на каждый день, длина — `$days`
     */
    public static function spread(int $total, int $days): array
    {
        Assert::greaterThanEq($total, 0, 'Количество не может быть отрицательным.');
        Assert::greaterThanEq($days, 1, 'В периоде нет дней.');

        $result = [];
        for ($i = 0; $i < $days; ++$i) {
            $result[] = intdiv(($i + 1) * $total, $days) - intdiv($i * $total, $days);
        }

        return $result;
    }
}

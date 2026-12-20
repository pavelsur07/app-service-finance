<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\PaymentPlan;

use App\Cash\Application\DTO\FxRateTable;

final readonly class TimelineRubValuation
{
    /**
     * Ряды уже рассчитаны в исходной валюте. Для прогноза фиксируем курс
     * на сегодня. Если оценка неполная, исключаем валюту целиком из итога.
     *
     * @param array<string,mixed> $native
     *
     * @return array<string,mixed>|null
     */
    public function convert(array $native, string $code, FxRateTable $rates, \DateTimeImmutable $from, \DateTimeImmutable $to, \DateTimeImmutable $today): ?array
    {
        $current = $rates->rateOn($code, $today);
        if (null === $current) {
            return null;
        }
        $now = $today->format('Y-m-d');
        $end = $to->format('Y-m-d');
        $historical = $to < $today;
        $openingRate = $historical ? $rates->rateOn($code, $from->modify('-1 day')) : $current;
        if (null === $openingRate && 0 !== bccomp($native['opening'], '0', 2)) {
            return null;
        }
        $result = [
            'current' => self::rub($native['current'], $current),
            'opening' => null === $openingRate ? '0.00' : self::rub($native['opening'], $openingRate),
            'adjustment' => '0.00', 'inflow' => '0.00', 'outflow' => '0.00', 'flows' => [],
        ];
        foreach ($native['series'] as $date => $amount) {
            if ($date < $now && $date > $end) {
                continue;
            }
            $rate = $date >= $now ? $current : $rates->rateOn($code, new \DateTimeImmutable($date));
            $day = $native['flows'][$date] ?? [];
            $input = $native['inputs'][$date] ?? '0.00';
            if (null === $rate) {
                foreach ([$amount, $input, ...array_values($day)] as $value) {
                    if (0 !== bccomp($value, '0', 2)) {
                        return null;
                    }
                }
                $result['series'][$date] = '0.00';
                continue;
            }
            $result['series'][$date] = self::rub($amount, $rate);
            if ($historical) {
                $result['adjustment'] = bcadd($result['adjustment'], self::rub($input, $rate), 2);
            }
            foreach ($day as $type => $value) {
                // В переводах обе стороны оцениваются по рублёвой сумме сделки, как в отчёте ДДС.
                $paired = '0.00';
                foreach ($native['legs'][$date][$type] ?? [] as $leg) {
                    $value = bcsub($value, $leg->amount, 2);
                    $paired = bcadd($paired, $leg->rubAmount, 2);
                }
                $rub = bcadd($paired, self::rub($value, $rate), 2);
                $result['flows'][$date][$type] = $rub;
                if ($historical || $date >= $now) {
                    $field = strtolower($type);
                    $result[$field] = bcadd($result[$field], $rub, 2);
                }
            }
        }
        $result['closing'] = $result['series'][$end];

        return $result;
    }

    private static function rub(string $amount, string $rate): string
    {
        return bcround(bcmul($amount, $rate, 10), 2);
    }
}

<?php

declare(strict_types=1);

namespace App\MarketplaceOzon\Domain;

use App\MarketplaceOzon\Application\DTO\OzonCabinetPayouts;
use App\MarketplaceOzon\Application\DTO\OzonPayout;

/**
 * Разбор балансов дня Ozon (`/v1/finance/balance`, окно — день) одного кабинета.
 *
 * - Долг — `total.closing_balance` последнего дня.
 * - Выплата дня — сумма `total.payments` ≠ 0: дат у выплат Ozon не отдаёт, дата — день окна.
 * - Следующая выплата — последняя + медиана интервалов между выплатами (нужно ≥ 2 выплат).
 * - `brokenDays` — соседние дни, где остаток на начало ≠ остатку на конец предыдущего: окно понято
 *   не так или день перечитан не весь — суммам такого кабинета верить нельзя.
 *
 * Суммы Ozon присылает числом с плавающей точкой; в копейки — округлением.
 */
final class OzonPayoutHistory
{
    /**
     * @param array<string, array<string, mixed>> $days день `YYYY-MM-DD` → ответ Ozon
     */
    public static function build(string $connectionRef, array $days): ?OzonCabinetPayouts
    {
        ksort($days);
        $payouts = [];
        $broken = 0;
        $last = null;
        $previous = null;
        foreach ($days as $day => $payload) {
            $total = $payload['total'] ?? null;
            $closing = \is_array($total) ? self::money($total['closing_balance'] ?? null) : null;
            if (null === $closing) {
                continue;
            }
            $date = new \DateTimeImmutable((string) $day);
            $opening = self::money($total['opening_balance'] ?? null);
            if (null !== $previous && null !== $opening && $previous['date']->modify('+1 day') == $date && $opening[0] !== $previous['closing']) {
                ++$broken;
            }
            $paid = 0;
            foreach (\is_array($total['payments'] ?? null) ? $total['payments'] : [] as $payment) {
                $paid += self::money($payment)[0] ?? 0;
            }
            if (0 !== $paid) {
                $payouts[] = new OzonPayout($date, abs($paid));
            }
            $previous = ['date' => $date, 'closing' => $closing[0]];
            $last = ['date' => $date, 'closing' => $closing];
        }
        if (null === $last) {
            return null;
        }

        return new OzonCabinetPayouts($connectionRef, $last['date'], $last['closing'][0], $last['closing'][1], array_reverse($payouts), self::expected($payouts), $broken);
    }

    /**
     * @param list<OzonPayout> $payouts по возрастанию даты
     */
    private static function expected(array $payouts): ?\DateTimeImmutable
    {
        $intervals = [];
        for ($i = 1, $n = \count($payouts); $i < $n; ++$i) {
            $intervals[] = (int) $payouts[$i - 1]->date->diff($payouts[$i]->date)->days;
        }
        if ([] === $intervals) {
            return null;
        }
        sort($intervals);

        return end($payouts)->date->modify(sprintf('+%d days', $intervals[intdiv(\count($intervals) - 1, 2)]));
    }

    /**
     * @return array{0: int, 1: string}|null копейки и валюта
     */
    private static function money(mixed $money): ?array
    {
        if (!\is_array($money) || !is_numeric($money['value'] ?? null)) {
            return null;
        }

        return [(int) round((float) $money['value'] * 100), \is_string($money['currency_code'] ?? null) ? $money['currency_code'] : 'RUB'];
    }
}

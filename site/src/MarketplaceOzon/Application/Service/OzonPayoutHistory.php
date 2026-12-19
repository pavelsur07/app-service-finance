<?php

declare(strict_types=1);

namespace App\MarketplaceOzon\Application\Service;

use App\MarketplaceOzon\Application\DTO\OzonCabinetPayouts;
use App\MarketplaceOzon\Application\DTO\OzonPayout;

/**
 * Разбор балансов дня Ozon (`/v1/finance/balance`, окно — день) одного кабинета.
 *
 * - Долг — `total.closing_balance` последнего дня (минус — продавец должен Ozon).
 * - Выплата дня — сумма `total.payments` в валюте остатка ≠ 0: дат у выплат Ozon не отдаёт, дата — день окна.
 * - Следующая выплата — последняя + нижняя медиана интервалов между выплатами (нужно ≥ 2 выплат);
 *   «просрочена» — только если данные уже дошли до ожидаемого дня.
 * - `brokenDays` — дни с выплатой в другой валюте и стыки соседних дней (остаток на начало ≠ концу предыдущего),
 *   если расхождения стыков в сумме не гасятся. Ozon относит часть операций к соседнему дню по-разному в начале и
 *   конце (прод 19.12.2026: +5,20 / −5,20 вокруг выплаты) — такие пары цепочку не ломают; непогашенный остаток —
 *   окно понято не так или день перечитан не весь, суммам кабинета верить нельзя.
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
        $seams = 0;
        $drift = 0;
        $last = null;
        foreach ($days as $day => $payload) {
            $total = $payload['total'] ?? null;
            $closing = \is_array($total) ? self::money($total['closing_balance'] ?? null) : null;
            if (null === $closing) {
                continue;
            }
            $date = new \DateTimeImmutable((string) $day);
            $opening = self::money($total['opening_balance'] ?? null);
            if (null !== $last && null !== $opening && $last['date']->modify('+1 day') == $date && $opening[0] !== $last['closing'][0]) {
                ++$seams;
                $drift += $opening[0] - $last['closing'][0];
            }
            $paid = 0;
            $foreign = false;
            foreach (\is_array($total['payments'] ?? null) ? $total['payments'] : [] as $payment) {
                $money = self::money($payment);
                if (null === $money) {
                    continue;
                }
                if ($money[1] !== $closing[1]) {
                    $foreign = true;
                    continue;
                }
                $paid += $money[0];
            }
            if ($foreign) {
                ++$broken;
            }
            if (0 !== $paid) {
                $payouts[] = new OzonPayout($date, abs($paid));
            }
            $last = ['date' => $date, 'closing' => $closing];
        }
        if (null === $last) {
            return null;
        }
        $expected = self::expected($payouts);

        return new OzonCabinetPayouts(
            $connectionRef,
            $last['date'],
            $last['closing'][0],
            $last['closing'][1],
            array_reverse($payouts),
            $expected,
            null !== $expected && $expected <= $last['date'],
            $broken + (0 === $drift ? 0 : $seams),
        );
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

        return $payouts[\count($payouts) - 1]->date->modify(sprintf('+%d days', $intervals[intdiv(\count($intervals) - 1, 2)]));
    }

    /**
     * @return array{0: int, 1: string}|null копейки и валюта
     */
    private static function money(mixed $money): ?array
    {
        if (!\is_array($money) || !is_numeric($money['value'] ?? null)) {
            return null;
        }

        return [(int) round((float) $money['value'] * 100), \is_string($money['currency_code'] ?? null) && '' !== $money['currency_code'] ? $money['currency_code'] : 'RUB'];
    }
}

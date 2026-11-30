<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Domain;

/**
 * Когорта дня заказа «дозревает» 30 дней: заказ ещё может быть выкуплен (p99 выкупа — 17 дней Ozon, 25 дней
 * WB, `stage-0.md`). Период дозревает, пока дозревает его последний день.
 */
final class CohortMaturity
{
    public const int CLOSE_DAYS = 30;

    public static function isOpen(\DateTimeImmutable $periodEnd, \DateTimeImmutable $today): bool
    {
        return $periodEnd->format('Y-m-d') >= $today->modify(sprintf('-%d days', self::CLOSE_DAYS))->format('Y-m-d');
    }
}

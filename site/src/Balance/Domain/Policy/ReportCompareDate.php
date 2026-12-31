<?php

declare(strict_types=1);

namespace App\Balance\Domain\Policy;

use App\Balance\Exception\BalanceLedgerException;

/** Дата сравнения отчёта «Баланс». */
final class ReportCompareDate
{
    public const string NONE = 'none';

    /**
     * @param string $requested дата, `none` или пустая строка — выбрать самим
     *
     * @return string|null null — без сравнения
     */
    public static function resolve(string $date, string $requested, ?string $startDate): ?string
    {
        if (self::NONE === $requested) {
            return null;
        }
        if ('' === $requested) {
            $monthEnd = LedgerAmount::date($date)->modify('last day of previous month')->format('Y-m-d');

            return null !== $startDate && $startDate <= $monthEnd ? $monthEnd : null;
        }
        LedgerAmount::date($requested);
        if ($requested >= $date) {
            throw new BalanceLedgerException('Дата сравнения должна быть раньше даты отчёта.');
        }

        return $requested;
    }
}

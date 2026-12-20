<?php

declare(strict_types=1);

namespace App\Cash\Enum\Accounts;

/** Почему «на начало + поступления − расход» не равно «на конец» в отчёте «Остатки и счета». */
enum AccountBalanceGapReason: string
{
    /** Начальный остаток счёта введён внутри периода. */
    case INITIAL_BALANCE = 'initial_balance';
    /** В периоде есть операции до даты начального остатка: регистр остатков их не учитывает. */
    case BEFORE_OPENING = 'before_opening';
    /** Регистр остатков разошёлся с операциями — нужен пересчёт. */
    case MISMATCH = 'mismatch';
}

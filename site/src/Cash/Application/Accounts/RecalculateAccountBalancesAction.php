<?php

declare(strict_types=1);

namespace App\Cash\Application\Accounts;

use App\Cash\Application\Service\Accounts\DailyBalanceRecalculator;
use App\Company\Entity\Company;
use Psr\Clock\ClockInterface;

/**
 * Пересчёт регистра ежедневных остатков всех счетов компании. Транзакция и блокировка — на каждый счёт
 * (`AccountBalanceService::recalculateDailyRange()`): счета независимы, повтор после сбоя безопасен, а одна
 * транзакция на все держала бы блокировки счетов до конца пересчёта.
 */
final readonly class RecalculateAccountBalancesAction
{
    public function __construct(
        private DailyBalanceRecalculator $recalculator,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(Company $company, \DateTimeImmutable $from, \DateTimeImmutable $to): void
    {
        // Регистр сам доходит до сегодня и последней операции; дальше были бы только пустые дни.
        $today = $this->clock->now()->setTime(0, 0);

        $this->recalculator->recalcRange($company, min($from, $today), min($to, $today));
    }
}

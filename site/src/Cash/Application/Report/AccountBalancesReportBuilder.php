<?php

declare(strict_types=1);

namespace App\Cash\Application\Report;

use App\Cash\Application\DTO\AccountBalanceGap;
use App\Cash\Application\DTO\AccountBalanceRow;
use App\Cash\Application\Service\Accounts\AccountBalanceProvider;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Enum\Accounts\AccountBalanceGapReason;
use App\Cash\Infrastructure\Query\CashReportQuery;
use App\Cash\Repository\Accounts\MoneyAccountRepository;
use App\Company\Entity\Company;

/**
 * «Остатки и счета»: остатки активных счетов — из регистра ежедневных остатков, обороты — из операций
 * (с переводами). Источники разные, поэтому строка может не сойтись: причину называет `AccountBalanceGap`.
 */
final readonly class AccountBalancesReportBuilder
{
    public function __construct(
        private MoneyAccountRepository $accounts,
        private AccountBalanceProvider $balances,
        private CashReportQuery $reportQuery,
    ) {
    }

    /** @return list<AccountBalanceRow> */
    public function build(Company $company, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $companyId = (string) $company->getId();
        $accounts = array_values($this->accounts->findByFilters(
            $company,
            null,
            null,
            true,
            null,
            ['type' => \SortDirection::Ascending, 'name' => \SortDirection::Ascending],
        ));
        $ids = array_map(static fn (MoneyAccount $account): string => (string) $account->getId(), $accounts);
        $opening = $this->balances->getOpeningBalancesUpToDate($company, $from, $ids);
        $closing = $this->balances->getClosingBalancesUpToDate($company, $to, $ids);
        $turnovers = $this->reportQuery->sumTurnoversByAccount($companyId, $ids, $from, $to);

        $rows = [];
        foreach ($accounts as $account) {
            $id = (string) $account->getId();
            $start = $opening[$id] ?? '0.00';
            $end = $closing[$id] ?? '0.00';
            $inflow = $turnovers[$id]['inflow'] ?? '0.00';
            $outflow = $turnovers[$id]['outflow'] ?? '0.00';
            $rows[] = new AccountBalanceRow(
                $id,
                $account->getName(),
                $account->getType(),
                $account->getCurrency(),
                $start,
                $inflow,
                $outflow,
                $end,
                $this->gap($companyId, $account, $from, $to, bcsub($end, bcsub(bcadd($start, $inflow, 2), $outflow, 2), 2)),
            );
        }

        return $rows;
    }

    private function gap(string $companyId, MoneyAccount $account, \DateTimeImmutable $from, \DateTimeImmutable $to, string $amount): ?AccountBalanceGap
    {
        if (0 === bccomp($amount, '0', 2)) {
            return null;
        }

        $openingDate = $account->getOpeningBalanceDate()->setTime(0, 0);
        if ($openingDate > $from) {
            $initial = $openingDate <= $to ? $account->getOpeningBalance() : '0';
            $rest = bcsub($amount, $initial, 2);
            if (0 === bccomp($rest, '0', 2)) {
                return new AccountBalanceGap(AccountBalanceGapReason::INITIAL_BALANCE, $amount, $openingDate);
            }

            // Запрос на счёт, но только для не сошедшихся счетов с начальным остатком позже начала периода — это единицы.
            $id = (string) $account->getId();
            $before = $this->reportQuery->sumTurnoversByAccount($companyId, [$id], $from, min($to, $openingDate->modify('-1 day')))[$id] ?? ['inflow' => '0', 'outflow' => '0'];
            $rest = bcadd($rest, bcsub($before['inflow'], $before['outflow'], 2), 2);
            if (0 === bccomp($rest, '0', 2)) {
                return new AccountBalanceGap(AccountBalanceGapReason::BEFORE_OPENING, $amount, $openingDate);
            }
            // Объяснимую часть не показываем: пересчёт уберёт только остальное.
            $amount = $rest;
        }

        return new AccountBalanceGap(AccountBalanceGapReason::MISMATCH, $amount);
    }
}

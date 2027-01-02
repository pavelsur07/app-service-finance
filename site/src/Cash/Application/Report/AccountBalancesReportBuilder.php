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
 * «Остатки и счета»: остатки счетов — из регистра ежедневных остатков, обороты — из операций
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
            null,
            null,
            ['type' => \SortDirection::Ascending, 'name' => \SortDirection::Ascending],
        ));
        $ids = array_map(static fn (MoneyAccount $account): string => (string) $account->getId(), $accounts);
        $opening = $this->balances->getOpeningBalancesUpToDate($company, $from, $ids);
        $closing = $this->balances->getClosingBalancesUpToDate($company, $to, $ids);
        $turnovers = $this->reportQuery->sumTurnoversByAccount($companyId, $ids, $from, $to);
        $beforeOpening = $this->reportQuery->sumTurnoversByAccount($companyId, $ids, $from, $to, beforeOpeningOnly: true);

        $facts = $this->reportQuery->accountFacts($companyId, $from, $to);
        $rows = [];
        foreach ($accounts as $account) {
            $id = (string) $account->getId();
            $start = $opening[$id] ?? '0.00';
            $end = $closing[$id] ?? '0.00';
            $inflow = $turnovers[$id]['inflow'] ?? '0.00';
            $outflow = $turnovers[$id]['outflow'] ?? '0.00';
            $fact = $facts[$id];
            $empty = !$fact['has_balance'] && !array_filter([$start, $end, $inflow, $outflow], static fn (string $v): bool => 0 !== bccomp($v, '0', 2));
            if (!$account->isActive() && $empty) {
                continue;
            }
            $number = $account->getAccountNumber();
            $rows[] = new AccountBalanceRow(
                $id,
                $account->getName(),
                $account->getType(),
                $account->getCurrency(),
                $start,
                $inflow,
                $outflow,
                $end,
                $this->gap($account, $from, $to, bcsub($end, bcsub(bcadd($start, $inflow, 2), $outflow, 2), 2), $beforeOpening[$id] ?? null),
                !$account->isActive(), $account->getMinimumSafeBalance(), $number ? mb_substr($number, -4) : null, $fact['last'], $fact['incoming'], $fact['outgoing'], $empty,
                $account->getOpeningBalanceDate()->format('Y-m-d'),
            );
        }

        return $rows;
    }

    /** @param array{inflow: string, outflow: string}|null $beforeOpening обороты периода до даты начального остатка */
    private function gap(MoneyAccount $account, \DateTimeImmutable $from, \DateTimeImmutable $to, string $amount, ?array $beforeOpening): ?AccountBalanceGap
    {
        $openingDate = $account->getOpeningBalanceDate()->setTime(0, 0);
        $initial = $openingDate > $from && $openingDate <= $to ? $account->getOpeningBalance() : '0';
        $ignored = null === $beforeOpening ? '0' : bcsub($beforeOpening['inflow'], $beforeOpening['outflow'], 2);

        // Сначала то, чего регистр не объясняет: начальный остаток и ранние операции могут погасить расхождение.
        $rest = bcadd(bcsub($amount, $initial, 2), $ignored, 2);
        if (0 !== bccomp($rest, '0', 2)) {
            return new AccountBalanceGap(AccountBalanceGapReason::MISMATCH, $rest);
        }
        if (0 === bccomp($amount, '0', 2)) {
            return null;
        }

        return new AccountBalanceGap(
            0 === bccomp($ignored, '0', 2) ? AccountBalanceGapReason::INITIAL_BALANCE : AccountBalanceGapReason::BEFORE_OPENING,
            $amount,
            $openingDate,
        );
    }
}

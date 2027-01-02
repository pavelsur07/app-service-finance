<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\Accounts;

use App\Cash\Repository\Accounts\MoneyAccountDailyBalanceRepository;
use App\Company\Entity\Company;

class AccountBalanceProvider
{
    public function __construct(private readonly MoneyAccountDailyBalanceRepository $dailyBalanceRepository)
    {
    }

    /**
     * @param array<int|string> $accountIds
     *
     * @return array<int|string,string> accountId => closingBalance
     */
    public function getClosingBalancesUpToDate(Company $company, \DateTimeInterface $date, array $accountIds): array
    {
        return $this->dailyBalanceRepository->latestBalances($company, $date, $accountIds, false);
    }

    /**
     * @param array<int|string> $accountIds
     *
     * @return array<int|string,string> accountId => openingBalance
     */
    public function getOpeningBalancesUpToDate(Company $company, \DateTimeInterface $date, array $accountIds): array
    {
        return $this->dailyBalanceRepository->latestBalances($company, $date, $accountIds, true);
    }
}

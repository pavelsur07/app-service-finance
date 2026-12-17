<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\PaymentPlan;

use App\Cash\Application\DTO\ForecastDTO;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Enum\FiatCurrency;
use App\Cash\Repository\Accounts\MoneyAccountDailyBalanceRepository;
use App\Cash\Repository\PaymentPlan\PaymentPlanRepository;
use App\Company\Entity\Company;
use Doctrine\DBAL\Connection;

final class ForecastBalanceService
{
    public function __construct(
        private MoneyAccountDailyBalanceRepository $dailyBalanceRepository,
        private PaymentPlanRepository $paymentPlanRepository,
        private Connection $connection,
    ) {
    }

    public function buildForecast(
        Company $company,
        \DateTimeInterface $from,
        \DateTimeInterface $to,
        ?MoneyAccount $account = null,
    ): ForecastDTO {
        $dto = new ForecastDTO();

        $fromDate = \DateTimeImmutable::createFromInterface($from)->setTime(0, 0);
        $toDate = \DateTimeImmutable::createFromInterface($to)->setTime(0, 0);

        if ($fromDate > $toDate) {
            return $dto;
        }

        if (null !== $account) {
            if ($account->getCompany()->getId() !== $company->getId()) {
                $dto->unavailableReason = 'Счёт недоступен.';

                return $dto;
            }
            if (FiatCurrency::RUB->value !== $account->getCurrency()) {
                $dto->unavailableReason = 'Прогноз доступен только для рублёвых счетов.';

                return $dto;
            }
        }

        $read = fn (): array => [
            $this->paymentPlanRepository->sumRubForecastByDay($company, $fromDate, $toDate, $account),
            $this->dailyBalanceRepository->getOpeningBalanceForDate($company, $fromDate, $account, FiatCurrency::RUB->value),
        ];
        $native = $this->connection->getNativeConnection();
        if ($this->connection->isTransactionActive() || ($native instanceof \PDO && $native->inTransaction())) {
            // Вызывающий уже владеет снимком. В тестах это транзакция DAMA.
            [$dayTotals, $opening] = $read();
        } else {
            [$dayTotals, $opening] = $this->connection->transactional(function () use ($read): array {
                $this->connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

                return $read();
            });
        }
        foreach ($dayTotals as $total) {
            if (bccomp($total['minimum'], '0', 2) < 0) {
                $dto->unavailableReason = 'В периоде есть плановые платежи с отрицательной суммой.';

                return $dto;
            }
        }
        $dto->openingBalance = bcadd($opening, '0', 2);
        $dto->hasGap = false;
        $balance = $dto->openingBalance;

        $current = $fromDate;
        while ($current <= $toDate) {
            $key = $current->format('Y-m-d');
            $inflow = $dayTotals[$key]['inflow'] ?? '0';
            $outflow = $dayTotals[$key]['outflow'] ?? '0';

            $balance = \bcsub(\bcadd($balance, $inflow, 2), $outflow, 2);
            $dto->series[$key] = $balance;

            if (\bccomp($balance, '0', 2) < 0) {
                $dto->hasGap = true;
            }

            $current = $current->modify('+1 day');
        }

        $dto->closingForecast = $balance;

        return $dto;
    }
}

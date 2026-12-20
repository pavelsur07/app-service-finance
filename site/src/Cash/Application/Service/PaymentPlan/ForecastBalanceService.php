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
        ?MoneyAccount $account,
        \DateTimeImmutable $today,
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

        $today = $today->setTime(0, 0);
        $read = fn (): array => [
            $toDate < $today ? [] : $this->paymentPlanRepository->sumRubForecastByDay($company, $today, $toDate, $account),
            $fromDate > $today ? null : $this->dailyBalanceRepository->getOpeningBalanceForDate($company, $fromDate, $account, FiatCurrency::RUB->value),
            $this->dailyBalanceRepository->rubClosingsByDay((string) $company->getId(), min($fromDate, $today), min($toDate, $today), $account),
        ];
        [$dayTotals, $opening, $facts] = $this->snapshot($read);

        return $this->project($fromDate, $toDate, $today, $dayTotals, $opening, $facts);
    }

    /**
     * @template T
     *
     * @param callable(): T $read
     *
     * @return T
     */
    public function snapshot(callable $read): mixed
    {
        $native = $this->connection->getNativeConnection();
        if ($this->connection->isTransactionActive() || ($native instanceof \PDO && $native->inTransaction())) {
            return $read();
        }

        return $this->connection->transactional(function () use ($read): mixed {
            $this->connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return $read();
        });
    }

    /**
     * @param array<string, array{inflow:string,outflow:string,minimum:string}> $dayTotals
     * @param array<string,string>                                              $facts
     */
    public function project(\DateTimeImmutable $fromDate, \DateTimeImmutable $toDate, \DateTimeImmutable $today, array $dayTotals, ?string $opening, array $facts): ForecastDTO
    {
        $dto = new ForecastDTO();
        $todayKey = $today->format('Y-m-d');
        $startKey = $fromDate->format('Y-m-d');
        $balance = $facts[$todayKey] ?? '0.00';
        foreach ($dayTotals as $date => $total) {
            if (bccomp($total['minimum'], '0', 2) < 0) {
                $dto->unavailableReason = 'В периоде есть плановые платежи с отрицательной суммой.';

                return $dto;
            }
            if ($date < $todayKey) {
                $dto->overdueInflow = bcadd($dto->overdueInflow, $total['inflow'], 2);
                $dto->overdueOutflow = bcadd($dto->overdueOutflow, $total['outflow'], 2);
            } elseif ($date < $startKey) {
                $balance = bcsub(bcadd($balance, $total['inflow'], 2), $total['outflow'], 2);
            }
        }

        $balance = bcsub($balance, $dto->overdueOutflow, 2);
        $dto->openingBalance = bcadd($opening ?? $balance, '0', 2);
        $dto->hasGap = false;
        for ($current = $fromDate; $current <= $toDate; $current = $current->modify('+1 day')) {
            $key = $current->format('Y-m-d');
            if ($current < $today) {
                $dto->series[$key] = $facts[$key] ?? '0.00';
                continue;
            }

            $balance = bcadd($balance, $dayTotals[$key]['inflow'] ?? '0', 2);
            $balance = bcsub($balance, $dayTotals[$key]['outflow'] ?? '0', 2);
            $dto->series[$key] = $balance;
            if (bccomp($balance, '0', 2) < 0) {
                $dto->hasGap = true;
            }
        }

        $dto->closingForecast = $dto->series[$toDate->format('Y-m-d')];

        return $dto;
    }
}

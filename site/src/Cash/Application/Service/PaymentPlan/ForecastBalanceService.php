<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\PaymentPlan;

use App\Cash\Application\DTO\ForecastDTO;
use Doctrine\DBAL\Connection;

final class ForecastBalanceService
{
    public function __construct(
        private Connection $connection,
    ) {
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
     * @param array<string,string> $facts
     */
    public function project(\DateTimeImmutable $fromDate, \DateTimeImmutable $toDate, \DateTimeImmutable $today, array $dayTotals, array $facts): ForecastDTO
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
                $dto->overdueOutflow = bcadd($dto->overdueOutflow, $total['outflow'], 2);
            } elseif ($date < $startKey) {
                $balance = bcsub(bcadd($balance, $total['inflow'], 2), $total['outflow'], 2);
            }
        }

        $balance = bcsub($balance, $dto->overdueOutflow, 2);
        for ($current = $fromDate; $current <= $toDate; $current = $current->modify('+1 day')) {
            $key = $current->format('Y-m-d');
            if ($current < $today) {
                $dto->series[$key] = $facts[$key] ?? '0.00';
                continue;
            }

            $balance = bcadd($balance, $dayTotals[$key]['inflow'] ?? '0', 2);
            $balance = bcsub($balance, $dayTotals[$key]['outflow'] ?? '0', 2);
            $dto->series[$key] = $balance;
        }

        return $dto;
    }
}

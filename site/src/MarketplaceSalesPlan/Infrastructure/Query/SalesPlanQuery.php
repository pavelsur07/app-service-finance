<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Infrastructure\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Webmozart\Assert\Assert;

/**
 * Чтение плана продаж компании.
 */
final readonly class SalesPlanQuery
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Ячейки плана листингов за период.
     *
     * @param list<string> $listingIds
     *
     * @return array<string, array{qty: int, amountMinor: int, costMinor: int}> ключ — «дата|listingId»
     */
    public function cells(string $companyId, array $listingIds, string $from, string $to): array
    {
        Assert::uuid($companyId);
        $result = [];
        foreach (array_chunk($listingIds, 1000) as $chunk) {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT listing_id, plan_date, sales_qty, sales_amount_minor, cost_amount_minor
                 FROM msp_plan_day
                 WHERE company_id = :companyId AND listing_id IN (:ids) AND plan_date BETWEEN :from AND :to',
                ['companyId' => $companyId, 'ids' => $chunk, 'from' => $from, 'to' => $to],
                ['ids' => ArrayParameterType::STRING],
            );
            foreach ($rows as $row) {
                $result[$row['plan_date'].'|'.$row['listing_id']] = [
                    'qty' => (int) $row['sales_qty'],
                    'amountMinor' => (int) $row['sales_amount_minor'],
                    'costMinor' => (int) $row['cost_amount_minor'],
                ];
            }
        }

        return $result;
    }

    /**
     * Итоги плана за период по листингам.
     *
     * @return array<string, array{qty: int, amountMinor: int, costMinor: int, days: int}> ключ — listingId
     */
    public function totalsByListing(string $companyId, string $from, string $to): array
    {
        Assert::uuid($companyId);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT listing_id, SUM(sales_qty) AS qty, SUM(sales_amount_minor) AS amount, SUM(cost_amount_minor) AS cost, COUNT(*) AS days
             FROM msp_plan_day
             WHERE company_id = :companyId AND plan_date BETWEEN :from AND :to
             GROUP BY listing_id',
            ['companyId' => $companyId, 'from' => $from, 'to' => $to],
        );
        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row['listing_id']] = [
                'qty' => (int) $row['qty'],
                'amountMinor' => (int) $row['amount'],
                'costMinor' => (int) $row['cost'],
                'days' => (int) $row['days'],
            ];
        }

        return $result;
    }

    /**
     * План листингов по дням периода (сумма по листингам).
     *
     * @param list<string> $listingIds
     *
     * @return array<string, array{qty: int, amountMinor: int, costMinor: int}> ключ — Y-m-d
     */
    public function dailyTotals(string $companyId, array $listingIds, string $from, string $to): array
    {
        Assert::uuid($companyId);
        $result = [];
        foreach (array_chunk($listingIds, 1000) as $chunk) {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT plan_date, SUM(sales_qty) AS qty, SUM(sales_amount_minor) AS amount, SUM(cost_amount_minor) AS cost
                 FROM msp_plan_day
                 WHERE company_id = :companyId AND listing_id IN (:ids) AND plan_date BETWEEN :from AND :to
                 GROUP BY plan_date',
                ['companyId' => $companyId, 'ids' => $chunk, 'from' => $from, 'to' => $to],
                ['ids' => ArrayParameterType::STRING],
            );
            foreach ($rows as $row) {
                $day = $result[(string) $row['plan_date']] ?? ['qty' => 0, 'amountMinor' => 0, 'costMinor' => 0];
                $result[(string) $row['plan_date']] = [
                    'qty' => $day['qty'] + (int) $row['qty'],
                    'amountMinor' => $day['amountMinor'] + (int) $row['amount'],
                    'costMinor' => $day['costMinor'] + (int) $row['cost'],
                ];
            }
        }

        return $result;
    }

    /**
     * Ячейки плана по точным парам «листинг × день».
     *
     * @param list<array{string, string}> $keys [listingId, Y-m-d]
     *
     * @return array<string, array{qty: int, amountMinor: int, costMinor: int}> ключ — «дата|listingId»
     */
    public function cellsByKeys(string $companyId, array $keys): array
    {
        Assert::uuid($companyId);
        $result = [];
        foreach (array_chunk($keys, 500) as $chunk) {
            $params = [$companyId];
            foreach ($chunk as [$listingId, $date]) {
                array_push($params, $listingId, $date);
            }
            $rows = $this->connection->fetchAllAssociative(
                'SELECT listing_id, plan_date, sales_qty, sales_amount_minor, cost_amount_minor
                 FROM msp_plan_day
                 WHERE company_id = ? AND (listing_id, plan_date) IN ('.implode(', ', array_fill(0, \count($chunk), '(?::uuid, ?::date)')).')',
                $params,
            );
            foreach ($rows as $row) {
                $result[$row['plan_date'].'|'.$row['listing_id']] = [
                    'qty' => (int) $row['sales_qty'],
                    'amountMinor' => (int) $row['sales_amount_minor'],
                    'costMinor' => (int) $row['cost_amount_minor'],
                ];
            }
        }

        return $result;
    }
}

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

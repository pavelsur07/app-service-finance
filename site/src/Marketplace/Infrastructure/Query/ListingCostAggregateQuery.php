<?php

declare(strict_types=1);

namespace App\Marketplace\Infrastructure\Query;

use App\Marketplace\Domain\PlPreview\AdStatisticsCostCategories;
use App\Marketplace\DTO\ListingCostCategoryAggregateDTO;
use App\Marketplace\DTO\UnallocatedCostCategoryAggregateDTO;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

final readonly class ListingCostAggregateQuery
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Затраты листингов по категориям за период — строки товаров Unit-экономики.
     *
     * Рекламные категории под статистикой (AdStatisticsCostCategories::codes()) исключены,
     * как в executeUnallocatedByPeriod(): реклама в этих строках идёт из статистики
     * MarketplaceAds, учётная сумма с привязкой к листингу посчитала бы её второй раз.
     *
     * @return array<string, list<ListingCostCategoryAggregateDTO>> keyed by listingId
     */
    public function executeByPeriod(
        string $companyId,
        ?string $marketplace,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
    ): array {
        $mpFilter = null !== $marketplace ? 'AND c.marketplace = :marketplace' : '';

        // net_amount / costs_amount / storno_amount — классификация по operation_type.
        // После Phase 2B operation_type гарантированно NOT NULL (см. UnprocessedCostsQuery).
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
            SELECT
                c.listing_id,
                cc.code                                                       AS category_code,
                cc.name                                                       AS category_name,
                SUM(CASE
                    WHEN (c.operation_type = 'storno')
                    THEN -ABS(c.amount)
                    ELSE ABS(c.amount)
                END)                                                          AS net_amount,
                SUM(CASE
                    WHEN (c.operation_type = 'storno')
                    THEN 0
                    ELSE ABS(c.amount)
                END)                                                          AS costs_amount,
                SUM(CASE
                    WHEN (c.operation_type = 'storno')
                    THEN ABS(c.amount)
                    ELSE 0
                END)                                                          AS storno_amount
            FROM marketplace_costs c
            JOIN marketplace_cost_categories cc ON cc.id = c.category_id
            WHERE c.company_id = :companyId
              AND c.cost_date >= :periodFrom
              AND c.cost_date <= :periodTo
              AND c.listing_id IS NOT NULL
              AND cc.code NOT IN (:adCodes)
              {$mpFilter}
            GROUP BY c.listing_id, cc.code, cc.name
            SQL,
            array_filter([
                'companyId' => $companyId,
                'periodFrom' => $from->format('Y-m-d'),
                'periodTo' => $to->format('Y-m-d'),
                'adCodes' => AdStatisticsCostCategories::codes(),
                'marketplace' => $marketplace,
            ], static fn ($v) => null !== $v),
            ['adCodes' => ArrayParameterType::STRING],
        );

        $result = [];
        foreach ($rows as $row) {
            $result[$row['listing_id']][] = new ListingCostCategoryAggregateDTO(
                listingId: $row['listing_id'],
                categoryCode: $row['category_code'],
                categoryName: $row['category_name'],
                netAmount: (string) $row['net_amount'],
                costsAmount: (string) $row['costs_amount'],
                stornoAmount: (string) $row['storno_amount'],
            );
        }

        return $result;
    }

    /**
     * Доля партнёров в обработке отправлений Ozon. В каноне оба вида Drop-off объединены.
     *
     * @param list<string> $listingIds
     *
     * @return array<string, array<string, int>> листинг => день => расход на партнёров в копейках
     */
    public function ozonPartnerDropoffByDay(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, array $listingIds): array
    {
        if ([] === $listingIds) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            "SELECT c.listing_id, c.cost_date,
                    ROUND(100 * SUM(CASE WHEN c.operation_type = 'storno' THEN -ABS(c.amount) ELSE ABS(c.amount) END)) AS minor
             FROM marketplace_costs c
             JOIN marketplace_cost_categories cc ON cc.id = c.category_id
             WHERE c.company_id = :company AND c.marketplace = 'ozon' AND cc.code = 'ozon_dropoff_apvz'
               AND c.cost_date BETWEEN :from AND :to AND c.listing_id IN (:ids)
             GROUP BY c.listing_id, c.cost_date",
            ['company' => $companyId, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'ids' => $listingIds],
            ['ids' => ArrayParameterType::STRING],
        );
        $result = [];
        foreach ($rows as $row) {
            $result[$row['listing_id']][$row['cost_date']] = (int) $row['minor'];
        }

        return $result;
    }

    /**
     * Затраты без листинга (хранение, акции, подписки…) по категориям за период.
     *
     * Рекламные категории под статистикой и предоплата рекламного баланса
     * (AdStatisticsCostCategories::codes()) исключены: в отчётах по листингам реклама идёт из
     * статистики MarketplaceAds, и учётная сумма здесь посчитала бы её второй раз.
     *
     * @return list<UnallocatedCostCategoryAggregateDTO>
     */
    public function executeUnallocatedByPeriod(
        string $companyId,
        ?string $marketplace,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
    ): array {
        $mpFilter = null !== $marketplace ? 'AND c.marketplace = :marketplace' : '';

        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
            SELECT
                c.marketplace,
                cc.code AS category_code,
                cc.name AS category_name,
                SUM(CASE WHEN c.operation_type = 'storno' THEN -ABS(c.amount) ELSE ABS(c.amount) END) AS net_amount,
                SUM(CASE WHEN c.operation_type = 'storno' THEN 0 ELSE ABS(c.amount) END)           AS costs_amount,
                SUM(CASE WHEN c.operation_type = 'storno' THEN ABS(c.amount) ELSE 0 END)           AS storno_amount
            FROM marketplace_costs c
            JOIN marketplace_cost_categories cc ON cc.id = c.category_id
            WHERE c.company_id = :companyId
              AND c.cost_date >= :periodFrom
              AND c.cost_date <= :periodTo
              AND c.listing_id IS NULL
              AND cc.code NOT IN (:adCodes)
              {$mpFilter}
            GROUP BY c.marketplace, cc.code, cc.name
            ORDER BY c.marketplace, cc.code
            SQL,
            array_filter([
                'companyId' => $companyId,
                'periodFrom' => $from->format('Y-m-d'),
                'periodTo' => $to->format('Y-m-d'),
                'adCodes' => AdStatisticsCostCategories::codes(),
                'marketplace' => $marketplace,
            ], static fn ($v) => null !== $v),
            ['adCodes' => ArrayParameterType::STRING],
        );

        return array_map(
            static fn (array $row): UnallocatedCostCategoryAggregateDTO => new UnallocatedCostCategoryAggregateDTO(
                marketplace: (string) $row['marketplace'],
                categoryCode: (string) $row['category_code'],
                categoryName: (string) $row['category_name'],
                netAmount: (string) $row['net_amount'],
                costsAmount: (string) $row['costs_amount'],
                stornoAmount: (string) $row['storno_amount'],
            ),
            $rows,
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Marketplace\Infrastructure\Query;

use App\Marketplace\DTO\ListingRevenueWithSppDTO;
use App\Marketplace\Enum\MarketplaceType;
use Doctrine\DBAL\Connection;

/**
 * Выручка с СПП (продажи − возвраты) и НДС с неё по листингам.
 *
 * Ozon — `sale_price` начисления by-day: сумма строки в форматах до и после 01.12.2026
 * (`docs/tasks/ozon-byday-dec-format`). WB — `total_revenue` продажи (retailAmount) и retailAmount
 * строки возврата. Нет цены с СПП (Ozon v3) — строка считается в missing, цена до СПП не подставляется.
 *
 * ponytail: JSON разбирается при чтении (dev: 12 тыс. строк — 0,4 с, 150 тыс. — 3,4 с); станет медленно — колонка
 * суммы с СПП в marketplace_sales / marketplace_returns.
 *
 * НДС округляется по листингу × дню, как в «Экономике SKU» (`SkuEconomicsQuery`).
 */
final readonly class ListingRevenueWithSppQuery
{
    /** Число из строки отчёта WB; пусто или не число — NULL, как отсутствие цены. */
    private const NUMBER = '^\s*(-?[0-9]+([.][0-9]+)?)\s*$';

    public function __construct(private Connection $connection)
    {
    }

    /**
     * @param array<string, int> $vatRates Y-m => ставка НДС, %; нет месяца — без НДС
     * @param list<string> $detailListingIds листинги, для которых нужны известные цены по дням
     *
     * @return array<string, ListingRevenueWithSppDTO> keyed by listingId
     */
    public function executeByPeriod(
        string $companyId,
        ?string $marketplace,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        array $vatRates,
        array $detailListingIds = [],
    ): array {
        $salesFilter = null !== $marketplace ? 'AND s.marketplace = :marketplace' : '';
        $returnsFilter = null !== $marketplace ? 'AND r.marketplace = :marketplace' : '';
        $rate = $this->rateSql($vatRates);
        $wbSaleAmount = $this->wbRetailAmountSql('s');
        $wbReturnAmount = $this->wbRetailAmountSql('r');

        $details = [] === $detailListingIds ? 'NULL' : "JSON_OBJECT_AGG(day, JSON_BUILD_OBJECT(
            'qty', sold, 'priced', priced, 'cost', ROUND(COALESCE(cost, 0) * 100),
            'sales', ROUND(COALESCE(sales, 0) * 100), 'net', ROUND(COALESCE(amount, 0) * 100),
            'rate', rate, 'missing', missing_sale
        )) FILTER (WHERE sold > 0 AND listing_id IN (:details))";

        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
            SELECT
                listing_id,
                SUM(amount)           AS revenue_with_spp,
                COALESCE(SUM(ROUND(amount * rate / (100 + rate), 2)), 0) AS vat,
                SUM(missing)          AS missing_rows,
                {$details} AS sale_days,
                SUM(CASE WHEN rate > 0 THEN missing ELSE 0 END) AS missing_vat_rows
            FROM (
                SELECT
                    listing_id,
                    day,
                    BOOL_OR(qty > 0 AND amount IS NULL) AS missing_sale,
                    SUM(qty) AS sold,
                    SUM(CASE WHEN cost_price IS NOT NULL THEN qty ELSE 0 END) AS priced,
                    SUM(qty * cost_price) AS cost,
                    SUM(amount) FILTER (WHERE qty > 0) AS sales,
                    {$rate}           AS rate,
                    SUM(amount)       AS amount,
                    COUNT(*) FILTER (WHERE amount IS NULL) AS missing
                FROM (
                    SELECT
                        s.listing_id,
                        s.sale_date AS day, s.quantity AS qty, s.cost_price,
                        CASE
                            WHEN s.marketplace = :ozon THEN (s.raw_data #>> '{commission,sale_price,amount}')::numeric
                            -- 0 пишется и при отсутствии цены в отчёте: отличаем по самой строке
                            WHEN s.marketplace = :wildberries AND s.total_revenue = 0 THEN {$wbSaleAmount}
                            ELSE s.total_revenue
                        END AS amount
                    FROM marketplace_sales s
                    WHERE s.company_id = :companyId
                      AND s.sale_date BETWEEN :periodFrom AND :periodTo
                      {$salesFilter}
                    UNION ALL
                    SELECT
                        r.listing_id,
                        r.return_date AS day, 0 AS qty, NULL AS cost_price,
                        -ABS(CASE
                            WHEN r.marketplace = :ozon THEN (r.raw_data #>> '{commission,sale_price,amount}')::numeric
                            WHEN r.marketplace = :wildberries THEN {$wbReturnAmount}
                            ELSE r.refund_amount
                        END) AS amount
                    FROM marketplace_returns r
                    WHERE r.company_id = :companyId
                      AND r.return_date BETWEEN :periodFrom AND :periodTo
                      {$returnsFilter}
                ) AS operations
                GROUP BY listing_id, day
            ) AS days
            GROUP BY listing_id
            SQL,
            array_filter([
                'companyId' => $companyId,
                'periodFrom' => $from->format('Y-m-d'),
                'periodTo' => $to->format('Y-m-d'),
                'marketplace' => $marketplace,
                'ozon' => MarketplaceType::OZON->value,
                'wildberries' => MarketplaceType::WILDBERRIES->value,
            ], static fn (?string $value): bool => null !== $value) + ([] === $detailListingIds ? [] : ['details' => $detailListingIds]),
            [] === $detailListingIds ? [] : ['details' => \Doctrine\DBAL\ArrayParameterType::STRING],
        );

        $result = [];
        foreach ($rows as $row) {
            $listingId = (string) $row['listing_id'];
            $result[$listingId] = new ListingRevenueWithSppDTO(
                listingId: $listingId,
                revenueWithSpp: null !== $row['revenue_with_spp'] ? (string) $row['revenue_with_spp'] : null,
                vat: (string) $row['vat'],
                missingRows: (int) $row['missing_rows'],
                missingVatRows: (int) $row['missing_vat_rows'],
                saleDays: isset($row['sale_days']) ? json_decode($row['sale_days'], true, flags: \JSON_THROW_ON_ERROR) : [],
            );
        }

        return $result;
    }

    private function wbRetailAmountSql(string $alias): string
    {
        return sprintf(
            "COALESCE(SUBSTRING(%1\$s.raw_data ->> 'retailAmount' FROM '%2\$s'), SUBSTRING(%1\$s.raw_data ->> 'retail_amount' FROM '%2\$s'))::numeric",
            $alias,
            self::NUMBER,
        );
    }

    /**
     * @param array<string, int> $vatRates
     */
    private function rateSql(array $vatRates): string
    {
        $cases = '';
        foreach ($vatRates as $month => $rate) {
            if ($rate > 0 && 1 === preg_match('/^\d{4}-\d{2}$/D', $month)) {
                $cases .= sprintf(" WHEN '%s' THEN %d", $month, $rate);
            }
        }

        return '' === $cases ? '0' : "CASE to_char(day, 'YYYY-MM')$cases ELSE 0 END";
    }
}

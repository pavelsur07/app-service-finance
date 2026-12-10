<?php

declare(strict_types=1);

namespace App\Inventory\Application;

use App\Inventory\Application\DTO\StockReportValuation;
use App\Inventory\Enum\FulfillmentScheme;
use App\Inventory\Infrastructure\Query\InventoryStockReportQuery;
use App\Marketplace\Enum\MarketplaceType;
use App\Marketplace\Facade\MarketplaceFacade;

/**
 * Стоимость остатков отчёта «Остатки»: остаток SKU × себестоимость листинга на дату снимка.
 * Строка округляется до копейки, итог — сумма округлённых строк, чтобы он сходился с таблицей.
 */
final readonly class StockReportValuator
{
    public function __construct(
        private InventoryStockReportQuery $stockReportQuery,
        private MarketplaceFacade $marketplaceFacade,
    ) {
    }

    public function value(
        string $companyId,
        MarketplaceType $source,
        FulfillmentScheme $scheme,
        \DateTimeImmutable $snapshotDate,
    ): StockReportValuation {
        $rows = $this->stockReportQuery->getQuantitiesBySku($companyId, $source, $scheme, $snapshotDate);

        $listingIds = array_values(array_unique(array_filter(array_column($rows, 'listing_id'))));
        $prices = $this->marketplaceFacade->getCostPricesForListingsOnDate($companyId, $listingIds, $snapshotDate);

        $costPrices = [];
        $values = [];
        $total = '0.00';
        $withoutCost = 0;
        foreach ($rows as $row) {
            $price = null !== $row['listing_id'] ? ($prices[$row['listing_id']] ?? null) : null;
            if (null === $price) {
                $withoutCost += bccomp($row['quantity'], '0', 3) > 0 ? 1 : 0;
                continue;
            }

            $sku = $row['source_sku'] ?? '';
            $costPrices[$sku] = $price;
            $values[$sku] = bcround(bcmul($row['quantity'], $price, 6), 2);
            $total = bcadd($total, $values[$sku], 2);
        }

        return new StockReportValuation($costPrices, $values, $total, $withoutCost);
    }
}

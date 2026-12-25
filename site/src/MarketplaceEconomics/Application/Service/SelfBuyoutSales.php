<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Application\Service;

use App\MarketplaceEconomics\Application\DTO\SelfBuyoutRow;
use App\MarketplaceEconomics\Application\DTO\SelfBuyoutSale;
use App\MarketplaceEconomics\Domain\SalePrices;
use App\MarketplaceOperations\Facade\MarketplaceOperationsFacadeInterface;

/** Продажи дня по ценам продавца: выбор цены в форме отметки и сверка отметок списка. */
final readonly class SelfBuyoutSales
{
    public function __construct(private MarketplaceOperationsFacadeInterface $operations)
    {
    }

    /** @return list<SelfBuyoutSale> продажи товара за день по возрастанию цены; чужой товар — пусто */
    public function ofDay(string $companyId, string $listingId, \DateTimeImmutable $date): array
    {
        $prices = new SalePrices($this->operations->saleOperations($companyId, [$listingId], $date, $date)[$listingId][$date->format('Y-m-d')] ?? []);
        $sales = [];
        foreach ($prices->units() as $price => $quantity) {
            // нулевую цену отметить нельзя
            if ($price > 0) {
                $sales[] = new SelfBuyoutSale($price, $prices->buyerPrice($price), $quantity);
            }
        }

        return $sales;
    }

    /**
     * Дополнить отметки списка продажами их дней: сколько продано, учтено по цене и усреднена ли цена.
     *
     * @param list<SelfBuyoutRow> $rows
     *
     * @return list<SelfBuyoutRow>
     */
    public function describe(string $companyId, array $rows): array
    {
        if ([] === $rows) {
            return [];
        }
        $dates = array_map(static fn (SelfBuyoutRow $row): string => $row->date, $rows);
        $listingIds = array_values(array_unique(array_map(static fn (SelfBuyoutRow $row): string => $row->listingId, $rows)));
        $operations = $this->operations->saleOperations($companyId, $listingIds, new \DateTimeImmutable(min($dates)), new \DateTimeImmutable(max($dates)));

        return array_map(static function (SelfBuyoutRow $row) use ($operations): SelfBuyoutRow {
            $units = (new SalePrices($operations[$row->listingId][$row->date] ?? []))->units();
            $sold = array_sum($units);

            return new SelfBuyoutRow(
                $row->id, $row->listingId, $row->date, $row->quantity,
                // у товара за день может быть несколько отметок, а витрина хранит их сумму
                null === $row->salePriceMinor ? $row->matchedQuantity : min($row->quantity, $units[$row->salePriceMinor] ?? 0),
                $row->agentFeeMinor, $row->goodsReturned, $row->pending, $row->counted, $row->salePriceMinor, $sold,
                // выкуплены все продажи дня — средняя точна и при разных ценах
                null === $row->salePriceMinor && \count($units) > 1 && $row->quantity < $sold,
            );
        }, $rows);
    }
}

<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Application\Service;

use App\MarketplaceEconomics\Application\DTO\SelfBuyoutRow;
use App\MarketplaceEconomics\Application\DTO\SelfBuyoutSale;
use App\MarketplaceEconomics\Domain\DayEconomicsCalculator;
use App\MarketplaceEconomics\Domain\SalePrices;
use App\MarketplaceOperations\Enum\OperationKind;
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
        $day = $date->format('Y-m-d');
        $prices = new SalePrices($this->operations->saleOperations($companyId, [$listingId => [$day]])[$listingId][$day] ?? []);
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
     * Дополнить отметки списка продажами их дней: сколько продано, учтено по цене и усреднена ли цена,
     * и разделить суммы витрины за день между отметками товара.
     *
     * @param list<SelfBuyoutRow> $rows
     *
     * @return list<SelfBuyoutRow>
     */
    public function describe(string $companyId, array $rows): array
    {
        $dates = [];
        foreach ($rows as $row) {
            $dates[$row->listingId][] = $row->date;
        }
        $pricesByDay = [];
        foreach ($this->operations->saleOperations($companyId, $dates) as $listingId => $days) {
            foreach ($days as $date => $operations) {
                $pricesByDay[$listingId][$date] = new SalePrices($operations);
            }
        }

        return array_map(static function (SelfBuyoutRow $row) use ($pricesByDay): SelfBuyoutRow {
            $prices = $pricesByDay[$row->listingId][$row->date] ?? new SalePrices([]);
            $units = $prices->units();
            $sold = array_sum($units);
            // у товара за день может быть несколько отметок, а витрина хранит сумму отметок одной цели
            $ofDay = $row->matchedQuantity;
            $price = $row->salePriceMinor;
            $before = min($row->takenBefore, $units[$price ?? 0] ?? 0);
            $matched = null === $price ? $ofDay : min($row->quantity, ($units[$price] ?? 0) - $before);
            // день пересчитывается или канон уже новее витрины — сумм этой отметки ещё нет
            $known = !$row->pending && $matched > 0 && $matched <= $ofDay && null !== $row->revenueMinor;

            return new SelfBuyoutRow(
                $row->id, $row->listingId, $row->date, $row->quantity,
                $matched,
                $row->agentFeeMinor, $row->goodsReturned, $row->pending, $row->counted, $row->salePriceMinor, $sold,
                // выкуплены все продажи дня — средняя точна и при разных ценах
                null === $row->salePriceMinor && \count($units) > 1 && $row->quantity < $sold,
                // одна отметка — сумма дня; у нескольких выручка цены делится, как в расчёте дня: до копейки
                $known ? ($matched === $ofDay || null === $price ? $row->revenueMinor : DayEconomicsCalculator::partAfter($prices->linked(OperationKind::SALE, $price), $before, $matched, $units[$price])) : null,
                $known && null !== $row->costPriceReturnMinor ? DayEconomicsCalculator::part($row->costPriceReturnMinor, $matched, $ofDay) : null,
                $row->purpose,
                $row->takenBefore,
            );
        }, $rows);
    }
}

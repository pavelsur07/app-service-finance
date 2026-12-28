<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Application\DTO;

use App\MarketplaceEconomics\Domain\SelfBuyoutPurpose;

/** Отметка самовыкупа в списке: сколько штук учтено в витрине дня и ждёт ли день пересчёта. */
final readonly class SelfBuyoutRow
{
    public function __construct(
        public string $id,
        public string $listingId,
        /** Y-m-d */
        public string $date,
        public int $quantity,
        /** Штук, учтённых в экономике дня: не больше проданных за день, с ценой — проданных по ней. */
        public int $matchedQuantity,
        public int $agentFeeMinor,
        public bool $goodsReturned,
        /** День витрины ещё не пересчитан с текущими отметками. */
        public bool $pending,
        /** День есть в витрине (данные маркетплейса за дату загружены и посчитаны). */
        public bool $counted = true,
        /** Цена продавца за штуку; null — не указана. */
        public ?int $salePriceMinor = null,
        /** Продано штук товара за день по любой цене. */
        public int $soldQuantity = 0,
        /** Цена не указана, а продажи дня — по разным ценам: взята средняя. */
        public bool $averaged = false,
        /**
         * Выручка, убранная из продаж, и возврат себестоимости: из витрины — сумма отметок товара за день, после
         * `SelfBuyoutSales::describe()` — доля этой отметки. Нечего показать или себестоимость не задана — null.
         */
        public ?int $revenueMinor = null,
        public ?int $costPriceReturnMinor = null,
        public SelfBuyoutPurpose $purpose = SelfBuyoutPurpose::PROMOTION,
        /** Штук этой цены за день занято отметкой другой цели: расчёт дня берёт её первой. */
        public int $takenBefore = 0,
    ) {
    }

    /** Штуки учтены, а возвращать нечего: себестоимость товара на дату не задана. */
    public function costPriceMissing(): bool
    {
        return null !== $this->revenueMinor && null === $this->costPriceReturnMinor;
    }
}

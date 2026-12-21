<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Application\DTO;

/** Отметка самовыкупа в списке: сколько штук учтено в витрине дня и ждёт ли день пересчёта. */
final readonly class SelfBuyoutRow
{
    public function __construct(
        public string $id,
        public string $listingId,
        /** Y-m-d */
        public string $date,
        public int $quantity,
        /** Штук, перенесённых в самовыкуп витриной дня (не больше проданных SKU за день). */
        public int $matchedQuantity,
        public int $agentFeeMinor,
        public bool $goodsReturned,
        /** День витрины ещё не пересчитан с текущими отметками. */
        public bool $pending,
        /** День есть в витрине (данные маркетплейса за дату загружены и посчитаны). */
        public bool $counted = true,
    ) {
    }
}

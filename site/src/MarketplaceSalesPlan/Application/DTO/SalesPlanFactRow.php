<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Application\DTO;

use App\MarketplaceSalesPlan\Domain\PlanFactCell;

/**
 * Строка «РнП»: период «Динамики» (`from`–`to`) или товар вида «Товары» (листинг или «Без листинга»
 * канала). `beforeFact` — период начинается раньше факта маркетплейса строки (у «Динамики» — любого из
 * фильтра): факт неполный, провал не подсвечивается.
 */
final readonly class SalesPlanFactRow
{
    public function __construct(
        public string $label,
        public PlanFactCell $cell,
        public bool $maturing,
        public ?string $from = null,
        public ?string $to = null,
        public ?string $listingId = null,
        public ?string $channel = null,
        public ?string $sku = null,
        public ?string $supplierSku = null,
        public ?string $size = null,
        public bool $outOfPlan = false,
        public bool $withoutListing = false,
        public bool $withoutCost = false,
        public bool $beforeFact = false,
    ) {
    }
}

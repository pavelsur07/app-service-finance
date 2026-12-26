<?php

declare(strict_types=1);

namespace App\Deals\Service\Request;

use App\Deals\Enum\DealItemKind;

final class UpdateDealItemRequest
{
    public function __construct(
        public readonly string $itemId,
        public readonly string $name,
        public readonly DealItemKind $kind,
        public readonly string $qty,
        public readonly string $price,
        public readonly ?string $unit = null,
        public readonly ?string $vatMode = null,
        public readonly ?int $vatRate = null,
        public readonly ?string $plannedCost = null,
    ) {
    }
}

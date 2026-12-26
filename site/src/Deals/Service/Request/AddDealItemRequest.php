<?php

declare(strict_types=1);

namespace App\Deals\Service\Request;

use App\Deals\Enum\DealItemKind;

final class AddDealItemRequest
{
    public function __construct(
        public readonly string $name,
        public readonly DealItemKind $kind,
        public readonly string $qty,
        public readonly string $price,
        public readonly ?string $unit = null,
        /** UUID записи от формы: повтор с ним возвращает уже созданное. */
        public readonly ?string $id = null,
        public readonly ?string $vatMode = null,
        public readonly ?int $vatRate = null,
        public readonly ?string $plannedCost = null,
    ) {
    }
}

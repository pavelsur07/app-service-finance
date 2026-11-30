<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Application\DTO;

/**
 * Строка файла плана как она есть: значения ячеек текстом, проверка — в ImportSalesPlanAction.
 */
final readonly class SalesPlanFileRow
{
    public function __construct(
        public int $rowNumber,
        public string $listingId,
        public string $date,
        public string $qty,
        public string $check,
        public string $unitCost,
    ) {
    }
}

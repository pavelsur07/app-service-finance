<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Application\DTO;

/**
 * Строка выгрузки плана «листинг × день». `null` — пустая ячейка (плана на день нет).
 */
final readonly class SalesPlanExportRow
{
    public function __construct(
        public string $listingId,
        public string $marketplace,
        public ?string $supplierSku,
        public string $marketplaceSku,
        public string $size,
        public ?string $name,
        public string $date,
        public ?int $qty,
        public ?int $checkMinor,
        public ?int $unitCostMinor,
    ) {
    }
}

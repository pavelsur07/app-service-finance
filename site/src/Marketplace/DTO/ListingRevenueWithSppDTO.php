<?php

declare(strict_types=1);

namespace App\Marketplace\DTO;

/** Выручка листинга по цене с СПП за вычетом возвратов и НДС с неё. */
final readonly class ListingRevenueWithSppDTO
{
    /** @param array<string, array{qty: int, priced: int, cost: int, sales: int, net: int, rate: int, missing: bool}> $saleDays по выбранным листингам, суммы в копейках */
    public function __construct(
        public string $listingId,
        /** null — ни у одной строки нет цены с СПП. */
        public ?string $revenueWithSpp,
        public string $vat,
        /** Строки без цены с СПП: в выручку и НДС не вошли. */
        public int $missingRows,
        /** Из них — в месяцах с НДС. */
        public int $missingVatRows,
        public array $saleDays = [],
    ) {
    }
}

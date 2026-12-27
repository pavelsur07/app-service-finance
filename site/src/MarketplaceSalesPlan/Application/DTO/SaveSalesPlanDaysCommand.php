<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Application\DTO;

/**
 * Дни месяца одного листинга из боковой панели «План» — значения полей текстом, как ввёл человек, и показанные до
 * правки (`was*`): по ним видно, что изменил он, а что успели изменить другие.
 */
final readonly class SaveSalesPlanDaysCommand
{
    /**
     * @param list<array{date: string, qty: string, was: string}> $days
     */
    public function __construct(
        public string $companyId,
        public string $listingId,
        public SalesPlanPageFilter $month,
        public string $qty,
        public string $wasQty,
        public string $check,
        public string $wasCheck,
        public string $cost,
        public string $wasCost,
        public array $days,
    ) {
    }
}

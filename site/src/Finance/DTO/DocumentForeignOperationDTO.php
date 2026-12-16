<?php

declare(strict_types=1);

namespace App\Finance\DTO;

use App\Finance\Enum\PlNature;

/**
 * Операция документа ОПиУ с основанием ДДС в иностранной валюте: вклад в доход или расход
 * по правилам регистра, в валюте оплаты.
 */
final readonly class DocumentForeignOperationDTO
{
    public function __construct(
        public string $currency,
        public \DateTimeImmutable $paidOn,
        public PlNature $nature,
        public string $amount,
    ) {
    }
}

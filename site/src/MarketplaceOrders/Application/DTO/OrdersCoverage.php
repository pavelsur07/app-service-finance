<?php

declare(strict_types=1);

namespace App\MarketplaceOrders\Application\DTO;

/**
 * Переведённые дни фактов канала компании: первый и последний день фактов, время последнего перевода.
 */
final readonly class OrdersCoverage
{
    public function __construct(
        public string $channel,
        public string $firstDate,
        public string $lastDate,
        public \DateTimeImmutable $lastTranslatedAt,
    ) {
    }
}

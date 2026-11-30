<?php

declare(strict_types=1);

namespace App\MarketplaceOrders\Application\DTO;

/**
 * Когорта «канал × день заказа × SKU × размер»: сколько продано (выкуплено) из заказов этого дня.
 * Поля заказов есть только у Ozon; у WB продажа берётся из отчёта о реализации — заказов нет (`null`).
 * Суммы — до СПП, копейки. В пути = заказано − продано − отменено.
 */
final readonly class OrderCohortRow
{
    public function __construct(
        public string $channel,
        public string $orderDate,
        public string $marketplaceSku,
        public string $size,
        public int $soldQty,
        public int $soldAmountMinor,
        public ?int $orderedQty,
        public ?int $orderedAmountMinor,
        public ?int $cancelledQty,
        public ?int $inTransitQty,
    ) {
    }
}

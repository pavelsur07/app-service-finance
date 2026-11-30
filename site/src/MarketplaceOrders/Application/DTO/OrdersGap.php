<?php

declare(strict_types=1);

namespace App\MarketplaceOrders\Application\DTO;

/**
 * Дни заказа канала, чей факт неполон: день источника ещё не переведён (или не переводится).
 * Ozon — сам день отправлений; WB — день отчёта и {@see \App\MarketplaceOrders\Domain\WbSaleTranslator::SALE_LAG_DAYS}
 * дней до него: продажи отчёта относятся к заказам этих дней.
 */
final readonly class OrdersGap
{
    public function __construct(
        public string $channel,
        public string $fromDate,
        public string $toDate,
    ) {
    }
}

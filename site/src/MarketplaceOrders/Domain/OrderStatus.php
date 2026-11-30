<?php

declare(strict_types=1);

namespace App\MarketplaceOrders\Domain;

/**
 * Исход строки заказа: заказан (в пути или в обработке), продан (выкуплен), отменён (включая возврат до
 * выкупа). Продажа WB — всегда `DELIVERED`.
 */
enum OrderStatus: string
{
    case ORDERED = 'ordered';
    case DELIVERED = 'delivered';
    case CANCELLED = 'cancelled';
}

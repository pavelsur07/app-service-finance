<?php

declare(strict_types=1);

namespace App\MarketplaceOrders\Facade;

use App\MarketplaceOrders\Application\DTO\OrderCohortRow;
use App\MarketplaceOrders\Application\DTO\OrdersCoverage;
use App\MarketplaceOrders\Application\DTO\OrdersGap;

/**
 * Продажи по дню заказа (когорты) для других модулей. Только чтение, транзакций не открывает.
 */
interface MarketplaceOrdersFacadeInterface
{
    /**
     * Когорты дней заказа в периоде (обе границы включительно), `channel` — `ozon` / `wildberries` / все.
     *
     * @return list<OrderCohortRow>
     */
    public function cohortRows(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, ?string $channel = null): array;

    /**
     * @return list<OrdersCoverage>
     */
    public function coverage(string $companyId): array;

    /**
     * Дни заказа с неполным фактом: день источника ещё не переведён или не переводится.
     *
     * @return list<OrdersGap>
     */
    public function gaps(string $companyId): array;
}

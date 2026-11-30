<?php

declare(strict_types=1);

namespace App\MarketplaceOrders\Facade;

use App\MarketplaceOrders\Application\DTO\OrderCohortRow;
use App\MarketplaceOrders\Application\DTO\OrdersCoverage;
use App\MarketplaceOrders\Application\DTO\OrdersGap;
use App\MarketplaceOrders\Command\TranslateOrdersCommand;
use App\MarketplaceOrders\Domain\OrderStatus;
use App\MarketplaceOrders\Domain\WbSaleTranslator;
use App\MarketplaceOrders\Infrastructure\Query\OrdersStore;
use App\MarketplaceRawFacts\Facade\MarketplaceRawFactsFacadeInterface;
use Doctrine\DBAL\Connection;
use Webmozart\Assert\Assert;

final readonly class MarketplaceOrdersFacade implements MarketplaceOrdersFacadeInterface
{
    public function __construct(
        private Connection $connection,
        private MarketplaceRawFactsFacadeInterface $sourceFacts,
        private OrdersStore $store,
    ) {
    }

    public function cohortRows(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, ?string $channel = null): array
    {
        Assert::uuid($companyId);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT channel, order_date, marketplace_sku, size,
                    COALESCE(SUM(quantity) FILTER (WHERE status = :delivered), 0) AS sold_qty,
                    COALESCE(SUM(amount_minor) FILTER (WHERE status = :delivered), 0) AS sold_amount,
                    SUM(quantity) AS ordered_qty,
                    SUM(amount_minor) AS ordered_amount,
                    COALESCE(SUM(quantity) FILTER (WHERE status = :cancelled), 0) AS cancelled_qty
             FROM mord_line
             WHERE company_id = :company AND order_date BETWEEN :from AND :to'.(null === $channel ? '' : ' AND channel = :channel').'
             GROUP BY channel, order_date, marketplace_sku, size
             ORDER BY order_date, channel, marketplace_sku, size',
            [
                'company' => $companyId,
                'from' => $from->format('Y-m-d'),
                'to' => $to->format('Y-m-d'),
                'delivered' => OrderStatus::DELIVERED->value,
                'cancelled' => OrderStatus::CANCELLED->value,
            ] + (null === $channel ? [] : ['channel' => $channel]),
        );

        return array_map(static function (array $row): OrderCohortRow {
            $sold = (int) $row['sold_qty'];
            // У WB строки — только продажи: заказанного и отменённого в данных нет.
            $orders = WbSaleTranslator::CHANNEL !== $row['channel'];
            $ordered = (int) $row['ordered_qty'];
            $cancelled = (int) $row['cancelled_qty'];

            return new OrderCohortRow(
                (string) $row['channel'],
                (string) $row['order_date'],
                (string) $row['marketplace_sku'],
                (string) $row['size'],
                $sold,
                (int) $row['sold_amount'],
                $orders ? $ordered : null,
                $orders ? (int) $row['ordered_amount'] : null,
                $orders ? $cancelled : null,
                $orders ? $ordered - $sold - $cancelled : null,
            );
        }, $rows);
    }

    public function coverage(string $companyId): array
    {
        Assert::uuid($companyId);

        return array_map(
            static fn (array $row): OrdersCoverage => new OrdersCoverage((string) $row['channel'], (string) $row['first_date'], (string) $row['last_date'], new \DateTimeImmutable((string) $row['translated_at'])),
            $this->connection->fetchAllAssociative(
                'SELECT channel, MIN(period_date) AS first_date, MAX(period_date) AS last_date, MAX(translated_at) AS translated_at
                 FROM mord_day WHERE company_id = :company GROUP BY channel ORDER BY channel',
                ['company' => $companyId],
            ),
        );
    }

    public function gaps(string $companyId): array
    {
        Assert::uuid($companyId);
        $states = $this->store->dayStates($companyId);
        $gaps = [];
        foreach (TranslateOrdersCommand::RESOURCES as $resource => [$channel]) {
            $lag = WbSaleTranslator::RESOURCE === $resource ? WbSaleTranslator::SALE_LAG_DAYS : 0;
            foreach (TranslateOrdersCommand::dueDays($this->sourceFacts, $states, $resource, $companyId) as $period) {
                $day = new \DateTimeImmutable($period->periodKey);
                $gaps[] = new OrdersGap($channel, $day->modify(sprintf('-%d days', $lag))->format('Y-m-d'), $day->format('Y-m-d'));
            }
        }

        return $gaps;
    }
}

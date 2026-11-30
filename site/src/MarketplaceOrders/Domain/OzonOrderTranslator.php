<?php

declare(strict_types=1);

namespace App\MarketplaceOrders\Domain;

/**
 * Отправление Ozon (факт `ozon.orders.fbo` / `.fbs`, контракт source-fact-envelope v1.7.1) → строки заказа,
 * по одной на SKU. День заказа — `created_at` по МСК; отправление другого дня не переводится — оно
 * приходит и в своём дне. FBS v4 `created_at` не отдаёт — день окна выгрузки. Цена — `{amount, currency}`
 * живого API или строка. Товар без SKU, количества или цены либо с ценой не в рублях (`price.currency`,
 * `currency_code`; нет — рубли) — исключение: день не переводится.
 */
final class OzonOrderTranslator
{
    public const string RESOURCE_FBO = 'ozon.orders.fbo';
    public const string RESOURCE_FBS = 'ozon.orders.fbs';
    public const string CHANNEL = 'ozon';

    /** Статусы отправлений Ozon (как у легаси `IngestOrderStatusMapper::mapOzon`) → исход. */
    public const array STATUSES = [
        'acceptance_in_progress' => OrderStatus::ORDERED,
        'awaiting_registration' => OrderStatus::ORDERED,
        'awaiting_approve' => OrderStatus::ORDERED,
        'awaiting_packaging' => OrderStatus::ORDERED,
        'awaiting_deliver' => OrderStatus::ORDERED,
        'not_accepted' => OrderStatus::ORDERED,
        'delivering' => OrderStatus::ORDERED,
        'driver_pickup' => OrderStatus::ORDERED,
        'arbitration' => OrderStatus::ORDERED,
        'client_arbitration' => OrderStatus::ORDERED,
        'delivered' => OrderStatus::DELIVERED,
        'cancelled' => OrderStatus::CANCELLED,
        'cancelled_from_split_pending' => OrderStatus::CANCELLED,
        'returning' => OrderStatus::CANCELLED,
        'returned' => OrderStatus::CANCELLED,
    ];

    /**
     * Статус вне словаря — «заказан»; гейт показывает такие статусы.
     */
    public static function status(string $raw): OrderStatus
    {
        return self::STATUSES[$raw] ?? OrderStatus::ORDERED;
    }

    public static function isKnown(string $raw): bool
    {
        return isset(self::STATUSES[$raw]);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return list<OrderLine>
     */
    public static function translate(array $payload, string $periodDate): array
    {
        $number = $payload['posting_number'] ?? null;
        if (!\is_string($number) || '' === $number) {
            throw new \UnexpectedValueException('posting has no posting_number');
        }
        // ponytail: FBS v4 без created_at — день окна выгрузки (±минуты у полуночи); точнее — публиковать in_process_at в ozon-fetcher.
        $created = $payload['created_at'] ?? null;
        $day = null === $created ? $periodDate : OrderLine::moscowDay($created);
        if ($day !== $periodDate) {
            return [];
        }
        $products = $payload['products'] ?? null;
        if (!\is_array($products) || !array_is_list($products)) {
            throw new \UnexpectedValueException(sprintf('posting %s has no products list', $number));
        }
        $raw = \is_string($payload['status'] ?? null) ? $payload['status'] : '';

        /** @var array<string, array{int, int}> $bySku SKU → [шт, копейки] */
        $bySku = [];
        foreach ($products as $product) {
            $sku = \is_array($product) ? ($product['sku'] ?? null) : null;
            $sku = \is_int($sku) || (\is_string($sku) && ctype_digit($sku)) ? (string) $sku : null;
            $quantity = \is_array($product) && \is_int($product['quantity'] ?? null) ? $product['quantity'] : 0;
            $price = \is_array($product) ? ($product['price'] ?? null) : null;
            $currencies = [\is_array($product) ? ($product['currency_code'] ?? null) : null];
            if (\is_array($price)) {
                $currencies[] = $price['currency'] ?? null;
                $price = $price['amount'] ?? null;
            }
            $price = OrderLine::minor($price);
            if (null === $sku || $quantity <= 0 || null === $price || $price < 0) {
                throw new \UnexpectedValueException(sprintf('posting %s has a product without sku, quantity or price', $number));
            }
            if ([] !== array_diff($currencies, [null, 'RUB'])) {
                throw new \UnexpectedValueException(sprintf('posting %s has a price not in RUB', $number));
            }
            [$qty, $amount] = $bySku[$sku] ?? [0, 0];
            $bySku[$sku] = [$qty + $quantity, $amount + $quantity * $price];
        }

        $lines = [];
        foreach ($bySku as $sku => [$quantity, $amount]) {
            $lines[] = new OrderLine($number, (string) $sku, $day, (string) $sku, '', $quantity, $amount, self::status($raw), $raw);
        }

        return $lines;
    }
}

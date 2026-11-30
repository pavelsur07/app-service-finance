<?php

declare(strict_types=1);

namespace App\MarketplaceOrders\Domain;

/**
 * Строка заказа одного SKU (Ozon) или продажа (WB) с днём заказа по МСК. `amountMinor` — до СПП за все
 * штуки строки, копейки.
 */
final readonly class OrderLine
{
    /** Версия правил перевода: смена — все дни переводятся заново. */
    public const string RULES_VERSION = '1';

    public function __construct(
        public string $orderRef,
        public string $lineKey,
        public string $orderDate,
        public string $marketplaceSku,
        public string $size,
        public int $quantity,
        public int $amountMinor,
        public OrderStatus $status,
        public string $rawStatus,
    ) {
    }

    /**
     * День по МСК из момента в ISO 8601; момент без пояса — UTC.
     */
    public static function moscowDay(mixed $moment): string
    {
        if (!\is_string($moment) || 1 !== preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $moment)) {
            throw new \UnexpectedValueException('order moment is not ISO 8601');
        }
        try {
            $at = new \DateTimeImmutable($moment, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            throw new \UnexpectedValueException('order moment is not ISO 8601');
        }

        return $at->setTimezone(new \DateTimeZone('Europe/Moscow'))->format('Y-m-d');
    }

    /**
     * Копейки из суммы источника (строка или число); не число — `null`.
     */
    public static function minor(mixed $value): ?int
    {
        if (\is_int($value) || \is_float($value)) {
            $value = (string) $value;
        }
        if (!\is_string($value) || 1 !== preg_match('/^-?\d+(\.\d+)?$/', trim($value))) {
            return null;
        }
        // Цена Ozon приходит с 4 знаками («1990.0000»): до копеек с округлением половины вверх.
        $scaled = bcmul(trim($value), '100', 4);

        return (int) bcadd($scaled, str_starts_with($scaled, '-') ? '-0.5' : '0.5', 0);
    }
}

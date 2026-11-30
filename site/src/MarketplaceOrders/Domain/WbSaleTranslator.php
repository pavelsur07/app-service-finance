<?php

declare(strict_types=1);

namespace App\MarketplaceOrders\Domain;

/**
 * Строка отчёта о реализации WB (факт `wb.finance.sales-report.daily`) → продажа с днём заказа или ничего.
 * Продажа — `docTypeName` «Продажа» с ненулевой выручкой до СПП (`retailPriceWithDisc` × `quantity`), то же
 * правило, что у `MarketplaceWb\Domain\SalesReportTranslator`. День заказа — `orderDt` (UTC) по МСК.
 * Валюта — поле `currency` (нет — рубли, как у канона); продажа не в рублях — исключение: витрина рублёвая.
 */
final class WbSaleTranslator
{
    public const string RESOURCE = 'wb.finance.sales-report.daily';
    /** Продажа приходит в отчёт не позже стольких дней после заказа — как закрытие когорты. */
    public const int SALE_LAG_DAYS = 30;
    public const string CHANNEL = 'wildberries';
    public const string UNKNOWN_SIZE = 'UNKNOWN';

    /**
     * @param array<string, mixed> $row
     */
    public static function translate(string $sourceKey, array $row): ?OrderLine
    {
        $doc = \is_string($row['docTypeName'] ?? null) ? trim($row['docTypeName']) : '';
        $quantity = \is_int($row['quantity'] ?? null) ? $row['quantity'] : 0;
        $price = OrderLine::minor($row['retailPriceWithDisc'] ?? null) ?? 0;
        if ('продажа' !== mb_strtolower($doc) || 0 === $quantity * $price) {
            return null;
        }
        $srid = $row['srid'] ?? null;
        $nmId = $row['nmId'] ?? null;
        if (!\is_string($srid) || '' === trim($srid) || !\is_int($nmId) || $nmId <= 0) {
            throw new \UnexpectedValueException(sprintf('sale %s has no srid or nmId', $sourceKey));
        }
        // Как у канона: валюта — трёхбуквенный `currency`, иначе рубли.
        $currency = \is_string($row['currency'] ?? null) && 3 === \strlen($row['currency']) ? $row['currency'] : 'RUB';
        if ('RUB' !== $currency) {
            throw new \UnexpectedValueException(sprintf('sale %s is not in RUB', $sourceKey));
        }
        $size = \is_string($row['techSize'] ?? null) && '' !== trim($row['techSize']) ? trim($row['techSize']) : self::UNKNOWN_SIZE;

        return new OrderLine(trim($srid), $sourceKey, OrderLine::moscowDay($row['orderDt'] ?? null), (string) $nmId, $size, $quantity, $quantity * $price, OrderStatus::DELIVERED, $doc);
    }
}

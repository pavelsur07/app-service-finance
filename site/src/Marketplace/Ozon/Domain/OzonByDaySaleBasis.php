<?php

declare(strict_types=1);

namespace App\Marketplace\Ozon\Domain;

/**
 * База выручки товара в начислении by-day (`posting.products[].commission`).
 *
 * До 01.12.2026 `sale_amount` = `seller_price` × qty (цена продавца до СПП, СПП внутри как `bonus`). С 01.12 Ozon
 * отдаёт `sale_amount` = `sale_price` + `coinvestment` (цена после СПП), `bonus` — доплату сверх него, а
 * `sale_commission` — null; это и есть признак (прод: 0 из 42 195 строк октября–ноября, 1273 из 1273 декабря).
 * Выручка в обоих форматах — `seller_price` × qty, чтобы месяцы сравнивались; Ozon платит `sale_amount` + `bonus`,
 * разница — зачёт СПП, который до 01.12 сидел в комиссии (`docs/tasks/ozon-byday-dec-format`).
 */
final class OzonByDaySaleBasis
{
    /**
     * @param array<mixed> $commission
     */
    public static function isSinceDecember(array $commission): bool
    {
        return \array_key_exists('sale_commission', $commission) && null === $commission['sale_commission'];
    }

    /**
     * Выручка до СПП нового формата со знаком `sale_amount`; null — строка старого формата или без нужных полей.
     *
     * @param array<mixed> $commission
     */
    public static function revenue(array $commission, mixed $quantity): ?string
    {
        $saleAmount = $commission['sale_amount']['amount'] ?? null;
        $sellerPrice = $commission['seller_price']['amount'] ?? null;
        if (!self::isSinceDecember($commission) || !\is_int($quantity) || $quantity < 1 || !is_numeric($saleAmount) || 0.0 === (float) $saleAmount || !is_numeric($sellerPrice)) {
            return null;
        }
        // у возврата отрицательны и sale_amount, и seller_price (прод 01–03.12: 14 из 14) — знак берём от sale_amount
        $gross = bcmul(ltrim((string) $sellerPrice, '-'), (string) $quantity, 2);

        return (float) $saleAmount < 0 ? bcmul($gross, '-1', 2) : $gross;
    }

    /**
     * Зачёт СПП нового формата: `sale_amount` + `bonus` − выручка до СПП (у продажи обычно < 0); null — старый формат.
     *
     * @param array<mixed> $commission
     */
    public static function sppOffset(array $commission, mixed $quantity): ?string
    {
        $revenue = self::revenue($commission, $quantity);
        if (null === $revenue) {
            return null;
        }
        $bonus = $commission['bonus']['amount'] ?? '0';

        return bcsub(bcadd((string) $commission['sale_amount']['amount'], is_numeric($bonus) ? (string) $bonus : '0', 2), $revenue, 2);
    }
}

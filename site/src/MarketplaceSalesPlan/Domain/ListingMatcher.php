<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Domain;

/**
 * Листинг для строки факта: SKU маркетплейса уже найден, остаётся размер. Пустой размер (Ozon) — листинг
 * SKU с наименьшим id, как канон (`MarketplaceOzon\Application\Action\TranslateOzonDayAction`); иначе листинг того же размера (кириллические двойники — латиница, как
 * `MarketplaceWb\Application\Action\TranslateWbDayAction`); не нашёлся, но листинг у карточки один — он.
 */
final class ListingMatcher
{
    /**
     * @param list<array{id: string, size: string}> $found листинги SKU
     */
    public static function match(array $found, string $size): ?string
    {
        if ([] === $found) {
            return null;
        }
        if ('' === trim($size)) {
            return min(array_column($found, 'id'));
        }
        foreach ($found as $listing) {
            if (self::normalize($listing['size']) === self::normalize($size)) {
                return $listing['id'];
            }
        }

        return 1 === \count($found) ? $found[0]['id'] : null;
    }

    private static function normalize(string $size): string
    {
        return strtr(mb_strtoupper(trim($size)), ['А' => 'A', 'В' => 'B', 'Е' => 'E', 'К' => 'K', 'М' => 'M', 'Н' => 'H', 'О' => 'O', 'Р' => 'P', 'С' => 'C', 'Т' => 'T', 'Х' => 'X']);
    }
}

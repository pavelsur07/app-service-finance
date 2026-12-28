<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Domain;

use Webmozart\Assert\Assert;

/**
 * Отметка самовыкупа на день: N штук листинга, вознаграждение агента за них (копейки, ≥ 0) и судьба
 * товара. Номер заказа неизвестен: с ценой продавца за штуку самовыкуп — продажи дня по этой цене, без неё — доля от
 * всех проданных за день штук SKU.
 */
final readonly class SelfBuyoutMark
{
    public function __construct(
        public string $listingId,
        public int $quantity,
        public int $agentFeeMinor,
        /** true — товар вернулся на склад продавца: себестоимость не списывается. */
        public bool $goodsReturned,
        /** Цена продавца за штуку, копейки; null — не указана. */
        public ?int $salePriceMinor = null,
        public SelfBuyoutPurpose $purpose = SelfBuyoutPurpose::PROMOTION,
    ) {
        Assert::uuid($listingId);
        Assert::greaterThan($quantity, 0);
        Assert::greaterThanEq($agentFeeMinor, 0);
        Assert::nullOrGreaterThan($salePriceMinor, 0);
    }
}

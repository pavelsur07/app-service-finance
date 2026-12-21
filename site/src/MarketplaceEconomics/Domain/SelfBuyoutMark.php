<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Domain;

use Webmozart\Assert\Assert;

/**
 * Отметка самовыкупа на день: N штук листинга, вознаграждение агента за них (копейки, ≥ 0) и судьба
 * товара. Номер заказа неизвестен — доля самовыкупа считается от проданных за день штук SKU.
 */
final readonly class SelfBuyoutMark
{
    public function __construct(
        public string $listingId,
        public int $quantity,
        public int $agentFeeMinor,
        /** true — товар вернулся на склад продавца: себестоимость не списывается. */
        public bool $goodsReturned,
    ) {
        Assert::uuid($listingId);
        Assert::greaterThan($quantity, 0);
        Assert::greaterThanEq($agentFeeMinor, 0);
    }
}

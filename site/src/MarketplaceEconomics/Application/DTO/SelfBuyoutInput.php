<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Application\DTO;

use Webmozart\Assert\Assert;

/** Отметка самовыкупа на запись: значение заменяет прежнее для листинга и дня. */
final readonly class SelfBuyoutInput
{
    public const MAX_QUANTITY = 100000;
    /** 100 млн ₽ — заведомо больше любого вознаграждения, держит расчёт долей в пределах int. */
    public const MAX_AGENT_FEE_MINOR = 10_000_000_000;

    public function __construct(
        public string $listingId,
        public \DateTimeImmutable $date,
        public int $quantity,
        /** Вознаграждение агента за все N штук, копейки. */
        public int $agentFeeMinor = 0,
        public bool $goodsReturned = true,
    ) {
        Assert::uuid($listingId);
        Assert::range($quantity, 1, self::MAX_QUANTITY);
        Assert::range($agentFeeMinor, 0, self::MAX_AGENT_FEE_MINOR);
    }

    public function key(): string
    {
        return $this->listingId.'|'.$this->date->format('Y-m-d');
    }
}

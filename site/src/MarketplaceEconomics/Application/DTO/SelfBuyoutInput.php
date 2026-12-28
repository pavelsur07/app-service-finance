<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Application\DTO;

use App\MarketplaceEconomics\Domain\SelfBuyoutPurpose;
use Webmozart\Assert\Assert;

/** Отметка самовыкупа на запись: значение заменяет прежнее для листинга, дня и цены продажи. */
final readonly class SelfBuyoutInput
{
    public const MAX_QUANTITY = 100000;
    /** 100 млн ₽ — заведомо больше любого вознаграждения, держит расчёт долей в пределах int. */
    public const MAX_AGENT_FEE_MINOR = 10_000_000_000;

    /** 99 999 999,99 ₽ — как у поля формы. */
    public const MAX_SALE_PRICE_MINOR = 9_999_999_999;

    public function __construct(
        public string $listingId,
        public \DateTimeImmutable $date,
        public int $quantity,
        /** Вознаграждение агента за все N штук, копейки. */
        public int $agentFeeMinor = 0,
        public bool $goodsReturned = true,
        /** Цена продавца за штуку, копейки; null — не указана, берётся средняя дня. */
        public ?int $salePriceMinor = null,
        /** Правка существующей отметки: цена меняется у неё, а не заводит вторую. */
        public ?string $id = null,
        /** null — не указана: у существующей отметки остаётся её цель, новая — «Продвижение». */
        public ?SelfBuyoutPurpose $purpose = null,
    ) {
        Assert::uuid($listingId);
        Assert::range($quantity, 1, self::MAX_QUANTITY);
        Assert::range($agentFeeMinor, 0, self::MAX_AGENT_FEE_MINOR);
        Assert::nullOrRange($salePriceMinor, 1, self::MAX_SALE_PRICE_MINOR);
        Assert::nullOrUuid($id);
    }

    public function key(): string
    {
        return $this->dayKey().'|'.$this->salePriceMinor.'|'.$this->purpose?->value;
    }

    public function withPurpose(SelfBuyoutPurpose $purpose): self
    {
        return new self($this->listingId, $this->date, $this->quantity, $this->agentFeeMinor, $this->goodsReturned, $this->salePriceMinor, $this->id, $purpose);
    }

    /** Товар и день: отметки одного товара за день. */
    public function dayKey(): string
    {
        return $this->listingId.'|'.$this->date->format('Y-m-d');
    }
}

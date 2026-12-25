<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Отметка самовыкупа: N штук листинга в дату, вознаграждение агента и судьба товара (`me_self_buyout`).
 * Одна отметка на листинг, день и цену продажи — unique `(company_id, listing_id, buyout_date, sale_price_minor)`
 * `NULLS NOT DISTINCT` (миграция Version20261225160000); CHECK `quantity > 0`, `agent_fee_minor >= 0`,
 * `sale_price_minor > 0` — в миграциях. Строки пишет `SelfBuyoutStore` через DBAL. Только схема.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'me_self_buyout')]
#[ORM\UniqueConstraint(name: 'uniq_me_self_buyout', columns: ['company_id', 'listing_id', 'buyout_date', 'sale_price_minor'])]
#[ORM\Index(name: 'idx_me_self_buyout_company_date', columns: ['company_id', 'buyout_date'])]
class SelfBuyout
{
    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    private string $id;

    #[ORM\Column(type: 'guid')]
    private string $companyId;

    #[ORM\Column(type: 'guid')]
    private string $listingId;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $buyoutDate;

    #[ORM\Column(type: 'integer')]
    private int $quantity;

    #[ORM\Column(type: 'money_amount_minor')]
    private int $agentFeeMinor;

    #[ORM\Column(type: 'boolean')]
    private bool $goodsReturned;

    /** Цена продавца за штуку; null — не указана. */
    #[ORM\Column(type: 'money_amount_minor', nullable: true)]
    private ?int $salePriceMinor;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(type: 'guid', nullable: true)]
    private ?string $updatedBy;
}

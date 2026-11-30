<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * План продаж листинга на день заказа: штуки, сумма продаж до СПП и себестоимость продаж в копейках.
 * Строка с нулём штук не хранится. `channel` — маркетплейс листинга на момент записи (фильтр экрана).
 * Пишет и читает модуль через DBAL (SalesPlanWriter, SalesPlanQuery); здесь только схема.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'msp_plan_day')]
#[ORM\UniqueConstraint(name: 'uniq_msp_plan_day_cell', columns: ['company_id', 'listing_id', 'plan_date'])]
#[ORM\Index(name: 'idx_msp_plan_day_company_date', columns: ['company_id', 'plan_date'])]
class SalesPlanDay
{
    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    private string $id;

    #[ORM\Column(type: 'guid')]
    private string $companyId;

    #[ORM\Column(type: 'guid')]
    private string $listingId;

    #[ORM\Column(type: 'string', length: 16)]
    private string $channel;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $planDate;

    #[ORM\Column(type: 'integer')]
    private int $salesQty;

    #[ORM\Column(type: 'money_amount_minor')]
    private int $salesAmountMinor;

    #[ORM\Column(type: 'money_amount_minor')]
    private int $costAmountMinor;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;
}

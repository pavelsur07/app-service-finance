<?php

declare(strict_types=1);

namespace App\MarketplaceOrders\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * День фактов кабинета, переведённый в `mord_line`: ревизия фактов, версия правил и контрольные суммы
 * строк (число, Σ штук, Σ копеек). Только схема.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'mord_day')]
class OrderDay
{
    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    private string $companyId;

    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 16)]
    private string $channel;

    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 64)]
    private string $connectionRef;

    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 16)]
    private string $source;

    #[ORM\Id]
    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $periodDate;

    #[ORM\Column(type: 'integer')]
    private int $factsRevision;

    #[ORM\Column(type: 'string', length: 32)]
    private string $rulesVersion;

    #[ORM\Column(type: 'integer')]
    private int $rowCount;

    // money_amount_minor — проектный BIGINT ↔ int (штатный bigint в DBAL 3 гидрирует строку), не деньги.
    #[ORM\Column(type: 'money_amount_minor')]
    private int $controlQty;

    #[ORM\Column(type: 'money_amount_minor')]
    private int $controlAmountMinor;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $translatedAt;
}

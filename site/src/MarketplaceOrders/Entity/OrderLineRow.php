<?php

declare(strict_types=1);

namespace App\MarketplaceOrders\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Строка заказа Ozon (SKU отправления) или продажа WB (строка отчёта) с днём заказа по МСК. Пишет
 * `OrdersStore` заменой дня источника кабинета (`period_date` — день фактов: у Ozon равен дню заказа,
 * у WB — день отчёта). `amount_minor` — до СПП за все штуки строки. Только схема.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'mord_line')]
#[ORM\Index(name: 'idx_mord_line_company_order_date', columns: ['company_id', 'order_date'])]
#[ORM\Index(name: 'idx_mord_line_day', columns: ['company_id', 'channel', 'connection_ref', 'source', 'period_date'])]
class OrderLineRow
{
    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    private string $companyId;

    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 16)]
    private string $channel;

    /** Ozon — номер отправления, WB — `srid`. */
    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 64)]
    private string $orderRef;

    /** Ozon — SKU, WB — ключ факта строки отчёта. */
    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 255)]
    private string $lineKey;

    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 64)]
    private string $connectionRef;

    /** `fbo`, `fbs` (Ozon) или `sales` (WB). */
    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 16)]
    private string $source;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $periodDate;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $orderDate;

    #[ORM\Column(type: 'string', length: 64)]
    private string $marketplaceSku;

    /** Ozon — пусто, WB — `techSize` или `UNKNOWN`. */
    #[ORM\Column(type: 'string', length: 64)]
    private string $size;

    #[ORM\Column(type: 'integer')]
    private int $quantity;

    #[ORM\Column(type: 'money_amount_minor')]
    private int $amountMinor;

    /** `ordered` / `delivered` / `cancelled`. */
    #[ORM\Column(type: 'string', length: 16)]
    private string $status;

    /** Статус Ozon как в источнике; у WB — `docTypeName`. */
    #[ORM\Column(type: 'string', length: 64)]
    private string $rawStatus;
}

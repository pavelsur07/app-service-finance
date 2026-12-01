<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Application\DTO;

/**
 * Подстановка в боковую панель «План» по месяцу-основе: факт листинга за месяц-основу (выкуплено, когорта по дню
 * заказа) и цена листинга на 1-е число месяца плана (`null` — цены нет). `qty` 0 — подставлять нечего;
 * `checkMinor` при 0 шт — `null`. `maturing` — месяц-основа ещё дозревает (факт занижен), `incomplete` — часть
 * дней раньше начала факта маркетплейса или не переведена.
 */
final readonly class SalesPlanBaseSuggestion
{
    public function __construct(
        public string $month,
        public string $label,
        public int $qty,
        public ?int $checkMinor,
        public ?int $unitCostMinor,
        public bool $maturing,
        public bool $incomplete,
    ) {
    }
}

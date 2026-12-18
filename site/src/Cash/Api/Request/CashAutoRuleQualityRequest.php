<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

/**
 * Период и страница отчётов качества автоправил (GET /api/cash/auto-rules/…/quality…).
 * `currency` и `direction` — только у операций покрытия.
 */
final readonly class CashAutoRuleQualityRequest
{
    public function __construct(
        /** Y-m-d, по умолчанию 1-е число текущего месяца. */
        public ?string $from = null,
        /** Y-m-d, по умолчанию сегодня. */
        public ?string $to = null,
        public ?string $page = null,
        /** Код валюты из отчёта (три заглавные буквы) или пусто. */
        public ?string $currency = null,
        /** INFLOW | OUTFLOW или пусто. */
        public ?string $direction = null,
    ) {
    }

    public function page(): int
    {
        return max(1, (int) $this->page);
    }
}

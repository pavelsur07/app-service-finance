<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

/**
 * Фильтры списка автоправил (GET /api/cash/auto-rules) — имена как в адресе страницы списка.
 * Неизвестные значения фильтров не применяются (как на странице); неверный период — 422.
 */
final readonly class CashAutoRuleListRequest
{
    public function __construct(
        public ?string $category = null,
        /** `1` — статья со вложенными. */
        public ?string $includeChildren = null,
        public ?string $action = null,
        public ?string $operationType = null,
        /** active (по умолчанию) | disabled | all */
        public ?string $status = null,
        public ?string $q = null,
        public ?string $page = null,
        /** Период показателей качества, Y-m-d; по умолчанию с 1-го числа месяца по сегодня. */
        public ?string $from = null,
        public ?string $to = null,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

use App\Cash\Enum\Transaction\CashDirection;

/**
 * Итог статьи ДДС за месяц проверки против среднего за три предыдущих, RUB.
 */
final readonly class CashCategoryMonthTotal
{
    public function __construct(
        public string $categoryName,
        public CashDirection $direction,
        public string $amount,
        public string $average,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

use App\Cash\Enum\Review\CashCategorySource;

/**
 * Точность источника статьи по выборке закрытых проверок.
 */
final readonly class CashCategoryReviewAccuracy
{
    public function __construct(
        public CashCategorySource $source,
        public int $checked,
        public int $confirmed,
    ) {
    }

    public function percent(): int
    {
        return 0 === $this->checked ? 0 : intdiv(100 * $this->confirmed, $this->checked);
    }
}

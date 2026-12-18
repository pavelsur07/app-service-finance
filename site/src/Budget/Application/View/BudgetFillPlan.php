<?php

declare(strict_types=1);

namespace App\Budget\Application\View;

/**
 * Итог помощника: только изменяемые ячейки (новая сумма ≠ текущей). `overwrite` — сколько из них
 * уже были заполнены. `skipped` — план продаж и правила. Для fact_month отдельно считаем
 * сохранённые суммы (`kept`) и статьи без ненулевого факта (`withoutFact`).
 */
final readonly class BudgetFillPlan
{
    /**
     * @param list<BudgetFillCell> $cells
     */
    public function __construct(
        public array $cells,
        public int $changed,
        public int $overwrite,
        public int $skipped,
        public int $kept = 0,
        public int $withoutFact = 0,
    ) {
    }

    /** Сверяем изменения при записи, включая прежние суммы и сохраняемые комментарии. */
    public function previewHash(): string
    {
        return hash('sha256', json_encode($this->cells, \JSON_THROW_ON_ERROR));
    }
}

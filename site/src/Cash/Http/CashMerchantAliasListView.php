<?php

declare(strict_types=1);

namespace App\Cash\Http;

use Pagerfanta\Pagerfanta;

/** Страница привязок «название продавца в выписке → контрагент». */
final readonly class CashMerchantAliasListView
{
    /**
     * @param Pagerfanta<array{normalized_name: string, display_name: string, counterparty_id: string}> $pager
     * @param list<array{normalized_name: string, display_name: string, counterparty_id: string}> $rows
     * @param array<string, string> $labels counterparty ID => метка (в т.ч. архивного)
     * @param array<string, int> $activeCounts по normalized_name: действующих привязок у названия
     */
    public function __construct(
        public Pagerfanta $pager,
        public array $rows,
        public array $labels,
        public array $activeCounts,
    ) {
    }

    /** Распознавание продавца по числу действующих привязок названия. */
    public static function recognition(int $activeCount): string
    {
        return match (true) {
            $activeCount > 1 => 'Неоднозначно',
            1 === $activeCount => 'Одна действующая привязка',
            default => 'Нет действующих привязок',
        };
    }
}

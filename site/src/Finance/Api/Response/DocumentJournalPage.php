<?php

declare(strict_types=1);

namespace App\Finance\Api\Response;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['items', 'total', 'page', 'limit', 'totals', 'filters', 'choices', 'categoryId'])]
final readonly class DocumentJournalPage
{
    /**
     * @param list<DocumentJournalRow> $items
     */
    public function __construct(
        public array $items,
        public int $total,
        public int $page,
        public int $limit,
        public ?DocumentJournalTotals $totals,
        public DocumentJournalFilters $filters,
        public DocumentJournalChoices $choices,
        public ?string $categoryId,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Finance\Api\Response;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['types', 'statuses', 'projects', 'responsibilityCenters', 'counterparties', 'categories'])]
final readonly class DocumentJournalChoices
{
    /**
     * @param list<DocumentJournalChoice>   $types
     * @param list<DocumentJournalChoice>   $statuses
     * @param list<DocumentJournalChoice>   $projects
     * @param list<DocumentJournalChoice>   $responsibilityCenters
     * @param list<DocumentJournalChoice>   $counterparties
     * @param list<DocumentJournalCategory> $categories
     */
    public function __construct(
        public array $types,
        public array $statuses,
        public array $projects,
        public array $responsibilityCenters,
        public array $counterparties,
        public array $categories,
    ) {
    }
}

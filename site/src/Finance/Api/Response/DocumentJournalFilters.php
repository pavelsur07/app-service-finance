<?php

declare(strict_types=1);

namespace App\Finance\Api\Response;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['q', 'dateFrom', 'dateTo', 'direction', 'type', 'status', 'number', 'counterpartyId', 'projectDirection', 'responsibilityCenter', 'category', 'amountFrom', 'amountTo', 'includeChildren'])]
final readonly class DocumentJournalFilters
{
    public function __construct(
        public ?string $q,
        public ?string $dateFrom,
        public ?string $dateTo,
        public ?string $direction,
        public ?string $type,
        public ?string $status,
        public ?string $number,
        public ?string $counterpartyId,
        public ?string $projectDirection,
        public ?string $responsibilityCenter,
        public ?string $category,
        public ?string $amountFrom,
        public ?string $amountTo,
        public bool $includeChildren,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Finance\Api\Response;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['id', 'category', 'project', 'responsibilityCenter', 'counterparty', 'comment', 'amount', 'currency', 'nature', 'contribution', 'foreign', 'refund'])]
final readonly class DocumentJournalOperation
{
    public function __construct(
        public string $id,
        public ?string $category,
        public ?string $project,
        public ?string $responsibilityCenter,
        public ?string $counterparty,
        public ?string $comment,
        public string $amount,
        public string $currency,
        public ?string $nature,
        public ?string $contribution,
        public ?DocumentJournalForeign $foreign,
        public bool $refund,
    ) {
    }
}

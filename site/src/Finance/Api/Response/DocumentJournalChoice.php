<?php

declare(strict_types=1);

namespace App\Finance\Api\Response;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['id', 'label', 'hint'])]
final readonly class DocumentJournalChoice
{
    public function __construct(
        public string $id,
        public string $label,
        public ?string $hint,
    ) {
    }
}

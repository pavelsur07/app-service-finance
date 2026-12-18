<?php

declare(strict_types=1);

namespace App\Finance\Api\Response;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['id', 'name', 'parentId'])]
final readonly class DocumentJournalCategory
{
    public function __construct(
        public string $id,
        public string $name,
        public ?string $parentId,
    ) {
    }
}

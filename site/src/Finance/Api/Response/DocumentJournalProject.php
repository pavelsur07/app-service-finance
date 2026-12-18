<?php

declare(strict_types=1);

namespace App\Finance\Api\Response;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['id', 'label', 'hint', 'level', 'selectable'])]
final readonly class DocumentJournalProject
{
    public function __construct(
        public string $id,
        public string $label,
        public ?string $hint,
        public int $level,
        public bool $selectable,
    ) {
    }
}

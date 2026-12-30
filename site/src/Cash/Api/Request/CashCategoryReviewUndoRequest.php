<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(schema: 'CashCategoryReviewUndoRequest', required: ['month', 'id', 'version'], properties: [
    new OA\Property(property: 'month', type: 'string', example: '2026-11'),
    new OA\Property(property: 'id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'version', description: 'undo_version строки', type: 'string'),
])]
final readonly class CashCategoryReviewUndoRequest
{
    public function __construct(
        public string $month,
        #[Assert\NotBlank]
        #[Assert\Regex(CashCategoryReviewVerdictRequest::UUID)]
        public string $id,
        public string $version,
    ) {
    }
}

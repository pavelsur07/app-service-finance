<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'CashCategoryReviewAiCheckRequest', required: ['month'], properties: [
    new OA\Property(property: 'month', type: 'string', example: '2026-11'),
])]
final readonly class CashCategoryReviewAiCheckRequest
{
    public function __construct(public string $month)
    {
    }
}

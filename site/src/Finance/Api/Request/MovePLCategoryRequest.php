<?php

declare(strict_types=1);

namespace App\Finance\Api\Request;

use App\Finance\Enum\PLCategoryMoveDirection;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['direction'])]
final readonly class MovePLCategoryRequest
{
    public function __construct(public PLCategoryMoveDirection $direction)
    {
    }
}

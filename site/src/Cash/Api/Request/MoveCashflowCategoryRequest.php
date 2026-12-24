<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use App\Cash\Enum\Transaction\CashflowCategoryMoveDirection;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['direction'])]
final readonly class MoveCashflowCategoryRequest
{
    public function __construct(public CashflowCategoryMoveDirection $direction)
    {
    }
}

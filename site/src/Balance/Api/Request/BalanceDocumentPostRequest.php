<?php

declare(strict_types=1);

namespace App\Balance\Api\Request;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['version', 'confirmZero'])]
final readonly class BalanceDocumentPostRequest
{
    public function __construct(
        public int $version,
        #[OA\Property(description: 'Подтверждение начала учёта с нулевыми остатками')]
        public bool $confirmZero,
    ) {
    }
}

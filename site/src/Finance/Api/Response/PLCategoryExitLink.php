<?php

declare(strict_types=1);

namespace App\Finance\Api\Response;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['href', 'label'])]
final readonly class PLCategoryExitLink
{
    public function __construct(
        public string $href,
        public string $label,
    ) {
    }
}

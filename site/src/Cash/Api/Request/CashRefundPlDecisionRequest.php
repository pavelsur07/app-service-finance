<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/** Решение и версия данных, по которым его приняли. */
#[OA\Schema]
final readonly class CashRefundPlDecisionRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[OA\Property(type: 'string', enum: ['reverse', 'keep', 'exclude', 'balance', 'reset'])]
        public string $choice,
        #[Assert\NotBlank]
        public string $version,
    ) {
    }
}

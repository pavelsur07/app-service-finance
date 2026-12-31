<?php

declare(strict_types=1);

namespace App\Balance\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(required: ['reason'])]
final readonly class BalanceRebuildRequest
{
    public function __construct(
        #[Assert\NotBlank(message: 'Укажите основание.', normalizer: 'trim')]
        public string $reason = '',
    ) {
    }
}

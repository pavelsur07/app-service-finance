<?php

declare(strict_types=1);

namespace App\Deals\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class AllocateCostRequest
{
    public function __construct(
        #[Assert\Uuid, Assert\NotBlank] public string $requestId,
        #[Assert\Uuid, Assert\NotBlank] public string $documentId,
        #[Assert\Uuid, Assert\NotBlank] public string $operationId,
        #[Assert\Positive, Assert\Regex('/^\d{1,13}(\.\d{1,2})?$/D')] public string $amount,
    ) {
    }
}

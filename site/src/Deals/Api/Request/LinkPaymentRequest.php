<?php

declare(strict_types=1);

namespace App\Deals\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class LinkPaymentRequest
{
    public function __construct(
        #[Assert\Uuid, Assert\NotBlank] public string $requestId,
        #[Assert\Choice(['RUB'])] public string $currency,
        #[Assert\Uuid, Assert\NotBlank] public string $cashId,
    ) {
    }
}

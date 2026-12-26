<?php

declare(strict_types=1);

namespace App\Deals\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class DetachPaymentRequest
{
    public function __construct(
        #[Assert\Uuid, Assert\NotBlank] public string $requestId,
        #[Assert\Uuid, Assert\NotBlank] public string $paymentId,
        #[Assert\NotBlank(normalizer: 'trim'), Assert\Length(max: 255)] public string $reason,
        #[Assert\Regex('/^[a-f0-9]{64}$/D')] public ?string $distributionVersion = null,
    ) {
    }
}

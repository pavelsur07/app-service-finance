<?php

declare(strict_types=1);

namespace App\Deals\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class RefundDealRequest
{
    public function __construct(
        #[Assert\Uuid, Assert\NotBlank] public string $requestId,
        #[Assert\NotBlank(normalizer: 'trim'), Assert\Length(max: 255)] public string $reason,
        #[Assert\Uuid, Assert\NotBlank] public string $cashId,
        #[Assert\NotBlank(allowNull: true), Assert\Uuid] public ?string $paymentId = null,
        #[Assert\NotBlank(allowNull: true), Assert\Uuid] public ?string $correctionId = null,
    ) {
    }
}

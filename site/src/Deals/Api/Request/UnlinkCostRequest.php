<?php

declare(strict_types=1);

namespace App\Deals\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class UnlinkCostRequest
{
    public function __construct(
        #[Assert\Uuid, Assert\NotBlank] public string $allocationId,
        #[Assert\NotBlank(normalizer: 'trim'), Assert\Length(max: 255)] public string $reason,
    ) {
    }
}

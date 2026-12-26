<?php

declare(strict_types=1);

namespace App\Deals\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class ConfirmDeductionRequest
{
    public function __construct(
        #[Assert\Uuid, Assert\NotBlank] public string $chargeId,
        #[Assert\Regex('/^[0-9]{1,12}([.][0-9]{1,2})?$/D'), Assert\NotBlank] public string $deductibleVat,
    ) {
    }
}

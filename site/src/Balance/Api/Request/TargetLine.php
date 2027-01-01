<?php

declare(strict_types=1);

namespace App\Balance\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class TargetLine
{
    public function __construct(
        public string $accountId,
        #[Assert\Choice(['increase', 'decrease'])] public string $direction,
        #[Assert\Regex('/^[0-9]+$/D'), Assert\NotBlank] public string $amount,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Deals\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class ScheduleRequest
{
    public function __construct(
        #[Assert\Uuid, Assert\NotBlank] public string $requestId,
        #[Assert\Choice(['RUB'])] public string $currency,
        #[Assert\Date, Assert\NotBlank] public string $plannedAt,
        #[Assert\Uuid, Assert\NotBlank] public string $categoryId,
        #[Assert\Regex('/^\d{1,12}([.]\d{1,2})?$/D'), Assert\Positive] public string $gross,
    ) {
    }
}

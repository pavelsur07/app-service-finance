<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

/** Номер страницы списка с постоянным размером страницы. */
final readonly class CashPageRequest
{
    public const LIMIT = 50;

    public function __construct(
        #[Assert\Range(min: 1, max: 1_000_000)]
        public int $page = 1,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

/** Страница журнала изменений отметок самовыкупа. */
final class SelfBuyoutHistoryRequest
{
    public function __construct(
        #[Assert\Positive]
        public int $page = 1,
        #[Assert\Range(min: 1, max: 200)]
        public int $limit = 50,
    ) {
    }
}

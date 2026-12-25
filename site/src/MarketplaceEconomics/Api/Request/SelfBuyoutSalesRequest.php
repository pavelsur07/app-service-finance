<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

/** Товар и день, продажи которых предложить для отметки. */
final class SelfBuyoutSalesRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Uuid]
        public string $listing_id = '',
        #[Assert\NotBlank]
        #[Assert\Date]
        public string $date = '',
    ) {
    }
}

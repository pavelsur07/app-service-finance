<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

/** Период подсказок — тот же, что у списка отметок. */
final class SelfBuyoutHintsRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Date]
        public string $from = '',
        #[Assert\NotBlank]
        #[Assert\Date]
        public string $to = '',
    ) {
    }

    /** @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable} */
    public function period(): array
    {
        return (new SelfBuyoutListRequest($this->from, $this->to))->period();
    }
}

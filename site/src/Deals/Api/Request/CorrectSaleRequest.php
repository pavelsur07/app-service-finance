<?php

declare(strict_types=1);

namespace App\Deals\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class CorrectSaleRequest
{
    /** @param array<string,string> $lineAmounts */
    public function __construct(
        #[Assert\Uuid, Assert\NotBlank] public string $requestId,
        #[Assert\NotBlank(normalizer: 'trim'), Assert\Length(max: 255)] public string $reason,
        #[Assert\Uuid, Assert\NotBlank] public string $saleId,
        #[Assert\NotBlank(normalizer: 'trim'), Assert\Length(max: 64)] public string $number,
        #[Assert\Date, Assert\NotBlank] public string $signedAt,
        public bool $increase,
        #[\OpenApi\Attributes\Property(type: 'object', additionalProperties: new \OpenApi\Attributes\AdditionalProperties(type: 'string'))]
        #[Assert\Count(min: 1), Assert\All([new Assert\NotBlank(), new Assert\Type('string'), new Assert\Regex('/^\d{1,13}(\.\d{1,2})?$/D'), new Assert\Positive()])] public array $lineAmounts,
    ) {
    }
}

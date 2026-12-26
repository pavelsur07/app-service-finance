<?php

declare(strict_types=1);

namespace App\Deals\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class LinkPaymentRequest
{
    /**
     * @param array<string,string>|null $saleAmounts
     * @param array<string,string>|null $advances
     */
    public function __construct(
        #[Assert\Uuid, Assert\NotBlank] public string $requestId,
        #[Assert\Choice(['RUB'])] public string $currency,
        #[Assert\Uuid, Assert\NotBlank] public string $cashId,
        #[\OpenApi\Attributes\Property(type: 'object', additionalProperties: new \OpenApi\Attributes\AdditionalProperties(type: 'string'), nullable: true)]
        #[Assert\All([new Assert\Type('string'), new Assert\NotNull()])] public ?array $saleAmounts = null,
        #[\OpenApi\Attributes\Property(type: 'object', additionalProperties: new \OpenApi\Attributes\AdditionalProperties(type: 'string'), nullable: true)]
        #[Assert\All([new Assert\Type('string'), new Assert\NotNull()])] public ?array $advances = null,
    ) {
    }
}

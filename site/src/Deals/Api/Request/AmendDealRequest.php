<?php

declare(strict_types=1);

namespace App\Deals\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class AmendDealRequest
{
    /** @param array<string,string|null> $changes
     * @param array<string,string> $remainingAmounts
     * @param array<string,string> $expectedRemaining
     */
    public function __construct(
        #[Assert\Uuid, Assert\NotBlank] public string $requestId,
        #[Assert\PositiveOrZero] public int $version,
        #[Assert\NotBlank(normalizer: 'trim'), Assert\Length(max: 64)] public string $number,
        #[Assert\Date, Assert\NotBlank] public string $signedAt,
        #[Assert\NotBlank(normalizer: 'trim'), Assert\Length(max: 255)] public string $reason,
        #[\OpenApi\Attributes\Property(type: 'object', additionalProperties: new \OpenApi\Attributes\AdditionalProperties(type: 'string', nullable: true))]
        #[Assert\All([new Assert\Type('string')])] public array $changes = [],
        #[\OpenApi\Attributes\Property(type: 'object', additionalProperties: new \OpenApi\Attributes\AdditionalProperties(type: 'string'))]
        #[Assert\All([new Assert\NotBlank(), new Assert\Type('string'), new Assert\Regex('/^\d{1,13}(\.\d{1,2})?$/D')])] public array $remainingAmounts = [],
        #[\OpenApi\Attributes\Property(type: 'object', additionalProperties: new \OpenApi\Attributes\AdditionalProperties(type: 'string'))]
        #[Assert\All([new Assert\NotBlank(), new Assert\Type('string'), new Assert\Regex('/^\d{1,13}(\.\d{1,2})?$/D')])] public array $expectedRemaining = [],
    ) {
    }
}

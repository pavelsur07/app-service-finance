<?php

declare(strict_types=1);

namespace App\Deals\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class PostSaleRequest
{
    /** @param array<string,string>|null $expenseCategories
     * @param array<string,string>|null $quantities
     * @param array<string,string>|null $lineAmounts
     * @param array<string,string>|null $costAmounts
     * @param array<string,string>|null $costItems
     */
    public function __construct(
        #[Assert\Uuid, Assert\NotBlank] public string $requestId,
        #[Assert\Choice(['RUB'])] public string $currency,
        #[Assert\Choice(['act', 'upd', 'invoice', 'other'])] public string $kind,
        #[Assert\NotBlank(normalizer: 'trim'), Assert\Length(max: 64)] public string $number,
        #[Assert\Date, Assert\NotBlank] public string $signedAt,
        #[Assert\Date, Assert\NotBlank] public string $recognizedAt,
        #[Assert\Date, Assert\NotBlank] public string $taxDate,
        #[Assert\Date, Assert\NotBlank] public string $dueDate,
        #[Assert\Uuid, Assert\NotBlank] public string $categoryId,
        #[Assert\Regex('/^\d{1,13}([.]\d{1,2})?$/D'), Assert\Positive] public string $gross,
        #[Assert\Uuid] public ?string $projectId = null,
        #[Assert\Uuid] public ?string $centerId = null,
        #[Assert\Uuid] public ?string $expenseCategoryId = null,
        #[Assert\Regex('/^[0-9]{1,13}([.][0-9]{1,2})?$/D'), Assert\NotBlank(allowNull: true)] public ?string $confirmedCost = null,
        #[\OpenApi\Attributes\Property(type: 'object', additionalProperties: new \OpenApi\Attributes\AdditionalProperties(type: 'string', format: 'uuid'), nullable: true)]
        #[Assert\All([new Assert\NotBlank(), new Assert\Uuid()])] public ?array $expenseCategories = null,
        #[\OpenApi\Attributes\Property(type: 'object', additionalProperties: new \OpenApi\Attributes\AdditionalProperties(type: 'string'), nullable: true)]
        #[Assert\All([new Assert\NotBlank(), new Assert\Type('string'), new Assert\Regex('/^\d{1,13}(\.\d{1,2})?$/D')])] public ?array $quantities = null,
        #[\OpenApi\Attributes\Property(type: 'object', additionalProperties: new \OpenApi\Attributes\AdditionalProperties(type: 'string'), nullable: true)]
        #[Assert\All([new Assert\NotBlank(), new Assert\Type('string'), new Assert\Regex('/^\d{1,13}(\.\d{1,2})?$/D')])] public ?array $lineAmounts = null,
        #[\OpenApi\Attributes\Property(type: 'object', additionalProperties: new \OpenApi\Attributes\AdditionalProperties(type: 'string'), nullable: true)]
        #[Assert\All([new Assert\NotBlank(), new Assert\Type('string'), new Assert\Regex('/^\d{1,13}(\.\d{1,2})?$/D')])] public ?array $costAmounts = null,
        #[\OpenApi\Attributes\Property(type: 'object', additionalProperties: new \OpenApi\Attributes\AdditionalProperties(type: 'string'), nullable: true)]
        #[Assert\All([new Assert\NotBlank(), new Assert\Type('string'), new Assert\Uuid()])] public ?array $costItems = null,
        #[Assert\Regex('/^[a-f0-9]{64}$/D')] public ?string $previewVersion = null,
        #[Assert\PositiveOrZero] public ?int $termsVersion = null,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(schema: 'CashCategoryReviewMaterialityRequest', required: ['threshold'], properties: [
    new OA\Property(property: 'threshold', description: 'Рубли, decimal-строка; null — считать от оборота', type: 'string', example: '150000.50', nullable: true),
])]
final readonly class CashCategoryReviewMaterialityRequest
{
    public const REQUIRE_ALL = [AbstractNormalizer::REQUIRE_ALL_PROPERTIES => true];

    public function __construct(
        #[Assert\NotBlank(allowNull: true, message: 'Порог — сумма в рублях больше нуля.')]
        #[Assert\Regex('/^(?=.*[1-9])\d{1,16}(\.\d{1,2})?$/D', message: 'Порог — сумма в рублях больше нуля.')]
        public ?string $threshold,
    ) {
    }
}

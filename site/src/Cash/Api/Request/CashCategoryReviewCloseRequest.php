<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(schema: 'CashCategoryReviewCloseRequest', required: ['month', 'review_id'], properties: [
    new OA\Property(property: 'month', type: 'string', example: '2026-11'),
    new OA\Property(property: 'review_id', description: 'UUID закрытия с экрана — ключ повтора', type: 'string', format: 'uuid'),
])]
final readonly class CashCategoryReviewCloseRequest
{
    public function __construct(
        public string $month,
        #[Assert\NotBlank]
        #[Assert\Regex(CashCategoryReviewVerdictRequest::UUID)]
        #[SerializedName('review_id')]
        public string $reviewId,
    ) {
    }
}

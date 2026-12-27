<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(required: ['category_id', 'ids'], properties: [
    new OA\Property(property: 'category_id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'ids', type: 'array', minItems: 1, maxItems: 500, items: new OA\Items(type: 'string', format: 'uuid')),
])]
final readonly class CashAssignmentPlanRequest
{
    /** @param list<string> $ids */
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Uuid(strict: false)]
        public string $category_id = '',
        #[Assert\Count(min: 1, max: 500, maxMessage: 'За один раз можно назначить не больше 500 операций. Сузьте фильтр или выберите меньше.')]
        #[Assert\All([new Assert\NotBlank(), new Assert\Type('string'), new Assert\Uuid(strict: false)])]
        public array $ids = [],
    ) {
    }
}

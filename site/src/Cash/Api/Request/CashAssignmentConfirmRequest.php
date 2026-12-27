<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(required: ['key', 'ids'], properties: [
    new OA\Property(property: 'key', description: 'Ключ повтора: один на попытку подтверждения, сохраняется при повторе запроса', type: 'string', format: 'uuid'),
    new OA\Property(property: 'ids', type: 'array', minItems: 1, maxItems: 500, items: new OA\Items(type: 'string', format: 'uuid')),
])]
final readonly class CashAssignmentConfirmRequest
{
    /** @param list<string> $ids */
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Uuid(strict: false)]
        public string $key = '',
        #[Assert\Count(min: 1, max: 500)]
        #[Assert\All([new Assert\NotBlank(), new Assert\Type('string'), new Assert\Uuid(strict: false)])]
        public array $ids = [],
    ) {
    }
}

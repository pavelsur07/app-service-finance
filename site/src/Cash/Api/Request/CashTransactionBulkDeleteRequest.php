<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(schema: 'CashTransactionBulkDeleteRequest', required: ['ids'], properties: [
    new OA\Property(property: 'ids', type: 'array', items: new OA\Items(type: 'string', format: 'uuid'), maxItems: 200, minItems: 1),
])]
final readonly class CashTransactionBulkDeleteRequest
{
    /**
     * @param list<string> $ids
     */
    public function __construct(
        #[Assert\Count(min: 1, max: 200)]
        #[Assert\All([new Assert\NotBlank(), new Assert\Uuid(strict: false)])]
        public array $ids = [],
    ) {
    }
}

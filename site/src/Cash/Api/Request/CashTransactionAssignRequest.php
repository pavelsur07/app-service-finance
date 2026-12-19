<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(required: ['field', 'items'], properties: [
    new OA\Property(property: 'field', type: 'string', enum: ['category', 'counterparty', 'project']),
    new OA\Property(property: 'items', type: 'array', minItems: 1, maxItems: 100, items: new OA\Items(type: 'object', required: ['id', 'value', 'expected'], properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'value', oneOf: [new OA\Schema(type: 'string', format: 'uuid', nullable: true), new OA\Schema(type: 'object', required: ['project_id', 'center_id'], properties: [new OA\Property(property: 'project_id', type: 'string', format: 'uuid'), new OA\Property(property: 'center_id', type: 'string', format: 'uuid')])]),
        new OA\Property(property: 'expected', oneOf: [new OA\Schema(type: 'string', format: 'uuid', nullable: true), new OA\Schema(type: 'object', required: ['project_id', 'center_id'], properties: [new OA\Property(property: 'project_id', type: 'string', format: 'uuid'), new OA\Property(property: 'center_id', type: 'string', format: 'uuid')])]),
    ])),
])]
final readonly class CashTransactionAssignRequest
{
    /** @param list<mixed> $items */
    public function __construct(
        #[Assert\Choice(['category', 'counterparty', 'project'])]
        public string $field = '',
        #[Assert\Count(min: 1, max: 100)]
        public array $items = [],
    ) {
    }
}

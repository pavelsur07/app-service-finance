<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'CashAutoRuleExplanation', required: ['id', 'revision', 'name', 'operation_type', 'priority', 'specificity', 'conditions', 'targets', 'action'], properties: [
    new OA\Property(property: 'id', type: 'string', format: 'uuid', nullable: true),
    new OA\Property(property: 'revision', type: 'integer'),
    new OA\Property(property: 'name', type: 'string'),
    new OA\Property(property: 'operation_type', type: 'string'),
    new OA\Property(property: 'priority', type: 'integer'),
    new OA\Property(property: 'specificity', type: 'integer'),
    new OA\Property(property: 'action', type: 'string'),
    new OA\Property(property: 'comparison_version', type: 'integer', enum: [1, 2]),
    new OA\Property(property: 'targets', type: 'array', items: new OA\Items(required: ['field', 'id', 'label'], properties: [
        new OA\Property(property: 'field', type: 'string'),
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'label', type: 'string', nullable: true),
    ], type: 'object')),
    new OA\Property(property: 'conditions', type: 'array', items: new OA\Items(required: ['field', 'operator', 'value', 'value_to', 'ref_id'], properties: [
        new OA\Property(property: 'field', type: 'string'),
        new OA\Property(property: 'operator', type: 'string'),
        new OA\Property(property: 'group', type: 'string', enum: ['REQUIRED', 'ALTERNATIVE', 'EXCLUSION']),
        new OA\Property(property: 'value', type: 'string', nullable: true),
        new OA\Property(property: 'ref_id', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'value_to', type: 'string', nullable: true),
    ], type: 'object')),
])]
final readonly class CashAutoRuleExplanation
{
}

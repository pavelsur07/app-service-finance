<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use OpenApi\Attributes as OA;

/** Контракт CashAssignmentBatchQuery: подтверждённый пакет. */
#[OA\Schema(
    schema: 'CashAssignmentBatchResponse',
    required: ['id', 'category', 'count', 'totals', 'undone'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'category', required: ['id', 'name'], properties: [new OA\Property(property: 'id', type: 'string', format: 'uuid'), new OA\Property(property: 'name', type: 'string')], type: 'object'),
        new OA\Property(property: 'count', type: 'integer'),
        new OA\Property(property: 'totals', type: 'array', items: new OA\Items(required: ['currency', 'direction', 'count', 'amount'], properties: [
            new OA\Property(property: 'currency', type: 'string'),
            new OA\Property(property: 'direction', type: 'string', enum: ['INFLOW', 'OUTFLOW']),
            new OA\Property(property: 'count', type: 'integer'),
            new OA\Property(property: 'amount', type: 'string'),
        ], type: 'object')),
        new OA\Property(property: 'undone', type: 'boolean'),
    ],
)]
final class CashAssignmentBatchSchema
{
}

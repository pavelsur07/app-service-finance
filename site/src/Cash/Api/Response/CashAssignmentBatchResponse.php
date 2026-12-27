<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use OpenApi\Attributes as OA;

/** Контракт CashAssignmentBatchQuery: подтверждённый пакет. */
#[OA\Schema(
    required: ['id', 'company_id', 'category', 'count', 'totals', 'undone', 'rule_id'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'company_id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'category', required: ['id', 'name'], properties: [new OA\Property(property: 'id', type: 'string', format: 'uuid'), new OA\Property(property: 'name', type: 'string')], type: 'object'),
        new OA\Property(property: 'count', type: 'integer'),
        new OA\Property(property: 'totals', type: 'array', items: new OA\Items(required: ['currency', 'direction', 'count', 'amount'], properties: [
            new OA\Property(property: 'currency', type: 'string'),
            new OA\Property(property: 'direction', type: 'string', enum: ['INFLOW', 'OUTFLOW']),
            new OA\Property(property: 'count', type: 'integer'),
            new OA\Property(property: 'amount', type: 'string'),
        ], type: 'object')),
        new OA\Property(property: 'undone', type: 'boolean'),
        new OA\Property(property: 'rule_id', description: 'Правило, созданное из назначения', type: 'string', format: 'uuid', nullable: true),
    ],
)]
final class CashAssignmentBatchResponse
{
}

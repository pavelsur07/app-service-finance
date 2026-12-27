<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use OpenApi\Attributes as OA;

/** Контракт ответа PrepareCashAssignmentAction. */
#[OA\Schema(
    schema: 'CashAssignmentPlanResponse',
    required: ['id', 'category', 'items', 'excluded', 'totals'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'category', required: ['id', 'name'], properties: [new OA\Property(property: 'id', type: 'string', format: 'uuid'), new OA\Property(property: 'name', type: 'string')], type: 'object'),
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(required: ['id', 'occurred_at', 'direction', 'currency', 'amount', 'description', 'reversal'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'occurred_at', type: 'string', format: 'date'),
            new OA\Property(property: 'direction', type: 'string', enum: ['INFLOW', 'OUTFLOW']),
            new OA\Property(property: 'currency', type: 'string'),
            new OA\Property(property: 'amount', type: 'string'),
            new OA\Property(property: 'description', type: 'string', nullable: true),
            new OA\Property(property: 'reversal', description: 'Направление обратно направлению статьи', type: 'boolean'),
        ], type: 'object')),
        new OA\Property(property: 'excluded', type: 'array', items: new OA\Items(required: ['id', 'reason', 'message'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'reason', type: 'string', enum: ['deleted', 'transfer', 'locked', 'parts', 'assigned', 'document']),
            new OA\Property(property: 'message', type: 'string'),
        ], type: 'object')),
        new OA\Property(property: 'totals', type: 'array', items: new OA\Items(required: ['currency', 'direction', 'count', 'amount'], properties: [
            new OA\Property(property: 'currency', type: 'string'),
            new OA\Property(property: 'direction', type: 'string', enum: ['INFLOW', 'OUTFLOW']),
            new OA\Property(property: 'count', type: 'integer'),
            new OA\Property(property: 'amount', type: 'string'),
        ], type: 'object')),
    ],
)]
final class CashAssignmentPlanSchema
{
}

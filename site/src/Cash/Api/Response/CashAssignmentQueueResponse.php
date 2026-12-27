<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use OpenApi\Attributes as OA;

/** Контракт ответа CashAssignmentQueueQuery::page(). */
#[OA\Schema(
    required: ['company_id', 'summary', 'import', 'groups', 'rows', 'total', 'page', 'limit'],
    properties: [
        new OA\Property(property: 'company_id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'summary', required: ['statuses', 'open_count', 'processing', 'conflicts', 'open_from'], properties: [
            new OA\Property(property: 'statuses', type: 'array', items: new OA\Items(required: ['status', 'count', 'totals'], properties: [
                new OA\Property(property: 'status', type: 'string', enum: ['transfer', 'assigned', 'locked', 'parts', 'document', 'suggested', 'unassigned']),
                new OA\Property(property: 'count', type: 'integer'),
                new OA\Property(property: 'totals', type: 'array', items: new OA\Items(required: ['currency', 'direction', 'count', 'amount'], properties: [
                    new OA\Property(property: 'currency', type: 'string'),
                    new OA\Property(property: 'direction', type: 'string', enum: ['INFLOW', 'OUTFLOW']),
                    new OA\Property(property: 'count', type: 'integer'),
                    new OA\Property(property: 'amount', type: 'string'),
                ], type: 'object')),
            ], type: 'object')),
            new OA\Property(property: 'open_count', type: 'integer'),
            new OA\Property(property: 'processing', description: 'Ответ ИИ ещё не пришёл', type: 'integer'),
            new OA\Property(property: 'conflicts', type: 'integer'),
            new OA\Property(property: 'open_from', description: 'Первая дата открытого периода', type: 'string', format: 'date', nullable: true),
        ], type: 'object'),
        new OA\Property(property: 'import', required: ['id', 'source', 'file_name', 'started_at', 'finished', 'source_rows', 'created', 'matched', 'duplicates', 'errors', 'skipped', 'deleted_later'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'source', type: 'string'),
            new OA\Property(property: 'file_name', type: 'string', nullable: true),
            new OA\Property(property: 'started_at', type: 'string', format: 'date-time'),
            new OA\Property(property: 'finished', type: 'boolean'),
            new OA\Property(property: 'source_rows', type: 'integer'),
            new OA\Property(property: 'created', type: 'integer'),
            new OA\Property(property: 'matched', type: 'integer'),
            new OA\Property(property: 'duplicates', type: 'integer'),
            new OA\Property(property: 'errors', type: 'integer'),
            new OA\Property(property: 'skipped', type: 'integer'),
            new OA\Property(property: 'deleted_later', type: 'integer'),
        ], type: 'object', nullable: true),
        new OA\Property(property: 'groups', type: 'array', items: new OA\Items(required: ['counterparty', 'direction', 'currency', 'count', 'amount', 'subgroups', 'subgroups_total'], properties: [
            new OA\Property(property: 'counterparty', required: ['id', 'name'], properties: [new OA\Property(property: 'id', type: 'string'), new OA\Property(property: 'name', type: 'string')], type: 'object', nullable: true),
            new OA\Property(property: 'direction', type: 'string', enum: ['INFLOW', 'OUTFLOW']),
            new OA\Property(property: 'currency', type: 'string'),
            new OA\Property(property: 'count', type: 'integer'),
            new OA\Property(property: 'amount', type: 'string'),
            new OA\Property(property: 'subgroups_total', description: 'В subgroups — до 50 самых крупных', type: 'integer'),
            new OA\Property(property: 'subgroups', type: 'array', items: new OA\Items(required: ['key', 'sample', 'uniform', 'count', 'amount', 'selectable', 'suggestion'], properties: [
                new OA\Property(property: 'key', type: 'string'),
                new OA\Property(property: 'sample', type: 'string', nullable: true),
                new OA\Property(property: 'uniform', description: 'false — нет устойчивого признака, выбор только по одной операции', type: 'boolean'),
                new OA\Property(property: 'count', type: 'integer'),
                new OA\Property(property: 'amount', type: 'string'),
                new OA\Property(property: 'selectable', type: 'integer'),
                new OA\Property(property: 'suggestion', required: ['source', 'id', 'name', 'category_id', 'category_name', 'confidence_percent', 'needs_review'], properties: [new OA\Property(property: 'source', type: 'string', enum: ['ai', 'rule']), new OA\Property(property: 'id', type: 'string', format: 'uuid'), new OA\Property(property: 'name', type: 'string', nullable: true), new OA\Property(property: 'category_id', type: 'string', format: 'uuid'), new OA\Property(property: 'category_name', type: 'string'), new OA\Property(property: 'confidence_percent', type: 'integer', nullable: true), new OA\Property(property: 'needs_review', type: 'boolean')], type: 'object', nullable: true),
            ], type: 'object')),
        ], type: 'object')),
        new OA\Property(property: 'rows', type: 'array', items: new OA\Items(required: ['id', 'status', 'occurred_at', 'direction', 'currency', 'amount', 'open_amount', 'description', 'account', 'counterparty', 'project_name', 'suggestions', 'conflict', 'processing', 'group'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'status', type: 'string', enum: ['locked', 'parts', 'document', 'suggested', 'unassigned']),
            new OA\Property(property: 'occurred_at', type: 'string', format: 'date'),
            new OA\Property(property: 'direction', type: 'string', enum: ['INFLOW', 'OUTFLOW']),
            new OA\Property(property: 'currency', type: 'string'),
            new OA\Property(property: 'amount', type: 'string'),
            new OA\Property(property: 'open_amount', type: 'string'),
            new OA\Property(property: 'description', type: 'string', nullable: true),
            new OA\Property(property: 'account', required: ['id', 'name'], properties: [new OA\Property(property: 'id', type: 'string'), new OA\Property(property: 'name', type: 'string')], type: 'object'),
            new OA\Property(property: 'counterparty', required: ['id', 'name'], properties: [new OA\Property(property: 'id', type: 'string'), new OA\Property(property: 'name', type: 'string')], type: 'object', nullable: true),
            new OA\Property(property: 'project_name', type: 'string', nullable: true),
            new OA\Property(property: 'suggestions', type: 'array', items: new OA\Items(required: ['source', 'id', 'name', 'category_id', 'category_name', 'confidence_percent', 'needs_review'], properties: [new OA\Property(property: 'source', type: 'string', enum: ['ai', 'rule']), new OA\Property(property: 'id', type: 'string', format: 'uuid'), new OA\Property(property: 'name', type: 'string', nullable: true), new OA\Property(property: 'category_id', type: 'string', format: 'uuid'), new OA\Property(property: 'category_name', type: 'string'), new OA\Property(property: 'confidence_percent', type: 'integer', nullable: true), new OA\Property(property: 'needs_review', type: 'boolean')], type: 'object')),
            new OA\Property(property: 'conflict', type: 'boolean'),
            new OA\Property(property: 'processing', type: 'boolean'),
            new OA\Property(property: 'group', type: 'string'),
        ], type: 'object')),
        new OA\Property(property: 'total', type: 'integer'),
        new OA\Property(property: 'page', type: 'integer'),
        new OA\Property(property: 'limit', type: 'integer'),
    ],
)]
final class CashAssignmentQueueResponse
{
}

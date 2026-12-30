<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** Проверка статей месяца: строки, группы, счётчики и сводки. Собирает CashCategoryReviewPage. */
#[OA\Schema(
    schema: 'CashCategoryReviewResponse',
    required: ['month', 'months', 'closed', 'items', 'total', 'page', 'limit', 'counts', 'groups', 'materiality', 'ai_check', 'totals', 'accuracy', 'accuracy_days', 'history'],
    properties: [
        new OA\Property(property: 'month', type: 'string', example: '2026-11'),
        new OA\Property(property: 'months', description: 'Доступные месяцы, последний завершённый — первым', type: 'array', items: new OA\Items(required: ['key', 'label'], properties: [
            new OA\Property(property: 'key', type: 'string'),
            new OA\Property(property: 'label', type: 'string', example: 'ноябрь 2026'),
        ], type: 'object')),
        new OA\Property(property: 'closed', type: 'boolean'),
        new OA\Property(property: 'items', description: 'Страница списка; в ответе на решение — только затронутые операции, оставшиеся в проверке', type: 'array', items: new OA\Items(ref: new Model(type: CashCategoryReviewRowResponse::class))),
        new OA\Property(property: 'total', description: 'Строк во всех страницах items', type: 'integer'),
        new OA\Property(property: 'page', type: 'integer'),
        new OA\Property(property: 'limit', type: 'integer'),
        new OA\Property(property: 'counts', description: 'По всему месяцу', required: ['queue', 'sample'], properties: [
            new OA\Property(property: 'queue', required: ['total', 'pending'], properties: [new OA\Property(property: 'total', type: 'integer'), new OA\Property(property: 'pending', type: 'integer')], type: 'object'),
            new OA\Property(property: 'sample', required: ['total', 'pending'], properties: [new OA\Property(property: 'total', type: 'integer'), new OA\Property(property: 'pending', type: 'integer')], type: 'object'),
        ], type: 'object'),
        new OA\Property(property: 'groups', type: 'array', items: new OA\Items(ref: new Model(type: CashCategoryReviewGroupResponse::class))),
        new OA\Property(property: 'materiality', required: ['threshold', 'source', 'auto_threshold', 'top_size'], properties: [
            new OA\Property(property: 'threshold', type: 'string', nullable: true),
            new OA\Property(property: 'source', type: 'string', enum: ['manual', 'auto', 'top']),
            new OA\Property(property: 'auto_threshold', type: 'string', nullable: true),
            new OA\Property(property: 'top_size', type: 'integer'),
        ], type: 'object'),
        new OA\Property(property: 'ai_check', required: ['refusal', 'checked', 'disagreed'], properties: [
            new OA\Property(property: 'refusal', description: 'Почему сейчас нельзя; null — можно', type: 'string', nullable: true),
            new OA\Property(property: 'checked', type: 'integer'),
            new OA\Property(property: 'disagreed', type: 'integer'),
        ], type: 'object'),
        new OA\Property(property: 'totals', type: 'array', items: new OA\Items(required: ['category', 'direction', 'amount', 'average'], properties: [
            new OA\Property(property: 'category', type: 'string'),
            new OA\Property(property: 'direction', type: 'string', enum: ['INFLOW', 'OUTFLOW']),
            new OA\Property(property: 'amount', type: 'string'),
            new OA\Property(property: 'average', type: 'string'),
        ], type: 'object')),
        new OA\Property(property: 'accuracy', type: 'array', items: new OA\Items(required: ['source', 'checked', 'confirmed', 'percent'], properties: [
            new OA\Property(property: 'source', type: 'string'),
            new OA\Property(property: 'checked', type: 'integer'),
            new OA\Property(property: 'confirmed', type: 'integer'),
            new OA\Property(property: 'percent', type: 'integer'),
        ], type: 'object')),
        new OA\Property(property: 'accuracy_days', type: 'integer'),
        new OA\Property(property: 'history', type: 'array', items: new OA\Items(required: ['id', 'period_from', 'period_to', 'closed_at', 'checked', 'corrected', 'corrected_amount', 'self_checked'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'period_from', type: 'string', format: 'date'),
            new OA\Property(property: 'period_to', type: 'string', format: 'date'),
            new OA\Property(property: 'closed_at', type: 'string', format: 'date-time'),
            new OA\Property(property: 'checked', type: 'integer'),
            new OA\Property(property: 'corrected', type: 'integer'),
            new OA\Property(property: 'corrected_amount', type: 'string', nullable: true),
            new OA\Property(property: 'self_checked', type: 'integer'),
        ], type: 'object')),
    ],
)]
final readonly class CashCategoryReviewResponse
{
    /** @param array<string, mixed> $data */
    public function __construct(private array $data)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->data;
    }
}

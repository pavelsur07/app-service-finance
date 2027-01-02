<?php

declare(strict_types=1);

namespace App\Finance\Api\Response;

use OpenApi\Attributes as OA;

/** Варианты выбора формы документа ОПиУ — те же, что принимает DocumentType. Контрагентов ищет /api/counterparties/search. */
#[OA\Schema(
    schema: 'DocumentFormOptionsResponse',
    required: ['defaultDate', 'types', 'categories', 'projects', 'responsibilityCenters'],
    properties: [
        new OA\Property(property: 'defaultDate', type: 'string', format: 'date'),
        new OA\Property(property: 'types', type: 'array', items: new OA\Items(required: ['value', 'label'], properties: [
            new OA\Property(property: 'value', type: 'string'),
            new OA\Property(property: 'label', type: 'string'),
        ], type: 'object')),
        new OA\Property(property: 'categories', description: 'Статьи ОПиУ в порядке дерева', type: 'array', items: new OA\Items(required: ['id', 'name', 'level', 'parentId', 'flow', 'selectable'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'level', type: 'integer'),
            new OA\Property(property: 'parentId', type: 'string', format: 'uuid', nullable: true),
            new OA\Property(property: 'selectable', type: 'boolean'),
            new OA\Property(property: 'flow', description: 'NONE — доход или расход по знаку суммы', type: 'string', enum: ['INCOME', 'EXPENSE', 'NONE']),
        ], type: 'object')),
        new OA\Property(property: 'projects', description: 'Проекты в порядке дерева', type: 'array', items: new OA\Items(required: ['id', 'name', 'level', 'parentId', 'disabled'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'level', type: 'integer'),
            new OA\Property(property: 'parentId', type: 'string', format: 'uuid', nullable: true),
            new OA\Property(property: 'disabled', description: 'Узел с дочерними', type: 'boolean'),
        ], type: 'object')),
        new OA\Property(property: 'responsibilityCenters', description: 'Действующие ЦФО; архивный ЦФО документа — в его карточке', type: 'array', items: new OA\Items(required: ['id', 'label'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'label', type: 'string'),
        ], type: 'object')),
    ],
)]
final readonly class DocumentFormOptionsResponse
{
    /** @param array<string, mixed> $body */
    public function __construct(private array $body)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->body;
    }
}

<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use OpenApi\Attributes as OA;

/** Карточка операции ДДС. Доступные действия решает сервер — клиент только показывает. */
#[OA\Schema(
    schema: 'CashTransactionCardResponse',
    required: ['id', 'occurred_at', 'direction', 'amount', 'currency', 'account', 'description', 'counterparty', 'project', 'responsibility_center', 'category', 'splits', 'source', 'documents', 'pnl', 'is_transfer', 'transfer_id', 'created_at', 'updated_at', 'deleted_at', 'actions'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'occurred_at', type: 'string', format: 'date'),
        new OA\Property(property: 'direction', type: 'string', enum: ['INFLOW', 'OUTFLOW']),
        new OA\Property(property: 'amount', description: 'Без знака, decimal-строка', type: 'string', example: '85000.00'),
        new OA\Property(property: 'currency', type: 'string', example: 'RUB'),
        new OA\Property(property: 'account', required: ['id', 'name'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'name', type: 'string'),
        ], type: 'object'),
        new OA\Property(property: 'description', type: 'string', nullable: true),
        new OA\Property(property: 'counterparty', required: ['id', 'name', 'is_archived'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'is_archived', type: 'boolean'),
        ], type: 'object', nullable: true),
        new OA\Property(property: 'project', required: ['id', 'name'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'name', type: 'string'),
        ], type: 'object', nullable: true),
        new OA\Property(property: 'responsibility_center', required: ['id', 'label', 'is_archived'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'label', type: 'string'),
            new OA\Property(property: 'is_archived', type: 'boolean'),
        ], type: 'object', nullable: true),
        new OA\Property(property: 'category', description: 'Статья для формы правки; при нескольких строках разбивки отправляется без изменений', required: ['id', 'name'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'name', type: 'string'),
        ], type: 'object', nullable: true),
        new OA\Property(property: 'splits', type: 'array', items: new OA\Items(required: ['category_id', 'path', 'amount'], properties: [
            new OA\Property(property: 'category_id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'path', description: 'Статья с родителями, от корня', type: 'array', items: new OA\Items(type: 'string')),
            new OA\Property(property: 'amount', type: 'string'),
        ], type: 'object')),
        new OA\Property(property: 'source', required: ['label', 'from_bank'], properties: [
            new OA\Property(property: 'label', type: 'string'),
            new OA\Property(property: 'from_bank', description: 'Загружена из банковской выписки', type: 'boolean'),
        ], type: 'object'),
        new OA\Property(property: 'documents', description: 'Неудалённые документы ОПиУ, новые первыми', type: 'array', items: new OA\Items(required: ['id', 'number', 'date', 'description', 'counterparty', 'amount'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'number', type: 'string', nullable: true),
            new OA\Property(property: 'date', type: 'string', format: 'date'),
            new OA\Property(property: 'description', type: 'string', nullable: true),
            new OA\Property(property: 'counterparty', type: 'string', nullable: true),
            new OA\Property(property: 'amount', type: 'string'),
        ], type: 'object')),
        new OA\Property(property: 'pnl', required: ['allocated', 'unallocated', 'state'], properties: [
            new OA\Property(property: 'allocated', type: 'string'),
            new OA\Property(property: 'unallocated', description: 'Отрицательное — превышение', type: 'string'),
            new OA\Property(property: 'state', type: 'string', enum: ['none', 'partial', 'full', 'over']),
        ], type: 'object'),
        new OA\Property(property: 'is_transfer', type: 'boolean'),
        new OA\Property(property: 'transfer_id', description: 'Нога перевода: меняется только сам перевод', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'deleted_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'actions', required: ['edit', 'delete', 'restore', 'create_document'], properties: [
            new OA\Property(property: 'edit', description: 'Правка и разбивка', type: 'boolean'),
            new OA\Property(property: 'delete', type: 'boolean'),
            new OA\Property(property: 'restore', type: 'boolean'),
            new OA\Property(property: 'create_document', description: 'null — действие не показывается', required: ['allowed', 'reason'], properties: [
                new OA\Property(property: 'allowed', type: 'boolean'),
                new OA\Property(property: 'reason', type: 'string', nullable: true),
            ], type: 'object', nullable: true),
        ], type: 'object'),
    ],
)]
final readonly class CashTransactionCardResponse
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

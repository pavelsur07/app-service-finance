<?php

declare(strict_types=1);

namespace App\Finance\Api\Response;

use OpenApi\Attributes as OA;

/** Документ ОПиУ. Доступные действия и ссылки решает сервер — клиент только показывает. */
#[OA\Schema(
    schema: 'DocumentCardResponse',
    required: ['id', 'version', 'date', 'number', 'type', 'typeLabel', 'status', 'statusLabel', 'unmapped', 'nature', 'refund', 'description', 'counterparty', 'project', 'responsibilityCenter', 'currency', 'fx', 'basis', 'operations', 'actions', 'links'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'version', description: 'Возвращается в запросе правки', type: 'string'),
        new OA\Property(property: 'date', type: 'string', format: 'date'),
        new OA\Property(property: 'number', type: 'string', nullable: true),
        new OA\Property(property: 'type', type: 'string'),
        new OA\Property(property: 'typeLabel', type: 'string'),
        new OA\Property(property: 'status', type: 'string', enum: ['DRAFT', 'ACTIVE', 'INACTIVE', 'TO_DELETE']),
        new OA\Property(property: 'statusLabel', type: 'string'),
        new OA\Property(property: 'unmapped', description: 'Создан без полного маппинга статей', type: 'boolean'),
        new OA\Property(property: 'nature', type: 'string', enum: ['INCOME', 'EXPENSE', 'MIXED', 'UNKNOWN']),
        new OA\Property(property: 'refund', type: 'boolean'),
        new OA\Property(property: 'description', type: 'string', nullable: true),
        new OA\Property(property: 'counterparty', required: ['id', 'name'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'name', type: 'string'),
        ], type: 'object', nullable: true),
        new OA\Property(property: 'project', required: ['id', 'name'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'name', type: 'string'),
        ], type: 'object', nullable: true),
        new OA\Property(property: 'responsibilityCenter', required: ['id', 'name'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'name', type: 'string'),
        ], type: 'object', nullable: true),
        new OA\Property(property: 'currency', description: 'Валюта сумм операций', type: 'string', example: 'RUB'),
        new OA\Property(property: 'fx', description: 'Курс ЦБ на дату оплаты; null — рублёвый документ', required: ['rate', 'rateDate', 'basisRub'], properties: [
            new OA\Property(property: 'rate', type: 'string', nullable: true),
            new OA\Property(property: 'rateDate', type: 'string', format: 'date', nullable: true),
            new OA\Property(property: 'basisRub', type: 'string', nullable: true),
        ], type: 'object', nullable: true),
        new OA\Property(property: 'basis', description: 'Операция ДДС', required: ['id', 'date', 'account', 'direction', 'amount', 'allocated', 'remaining', 'available'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'date', type: 'string', format: 'date'),
            new OA\Property(property: 'account', type: 'string'),
            new OA\Property(property: 'direction', type: 'string', enum: ['INFLOW', 'OUTFLOW']),
            new OA\Property(property: 'amount', type: 'string'),
            new OA\Property(property: 'allocated', type: 'string'),
            new OA\Property(property: 'remaining', type: 'string'),
            new OA\Property(property: 'available', description: 'Остаток без операций этого документа', type: 'string'),
        ], type: 'object', nullable: true),
        new OA\Property(property: 'operations', type: 'array', items: new OA\Items(required: ['id', 'category', 'nature', 'refund', 'amount', 'amountRub', 'counterparty', 'project', 'responsibilityCenter', 'comment'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'category', required: ['id', 'name'], properties: [
                new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'name', type: 'string'),
            ], type: 'object', nullable: true),
            new OA\Property(property: 'nature', type: 'string', enum: ['INCOME', 'EXPENSE'], nullable: true),
            new OA\Property(property: 'refund', description: 'Возврат: вычитается', type: 'boolean'),
            new OA\Property(property: 'amount', type: 'string'),
            new OA\Property(property: 'amountRub', description: 'Вклад в ОПиУ; null — нет статьи или курса', type: 'string', nullable: true),
            new OA\Property(property: 'counterparty', type: 'string', nullable: true),
            new OA\Property(property: 'project', required: ['id', 'name'], properties: [
                new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'name', type: 'string'),
            ], type: 'object', nullable: true),
            new OA\Property(property: 'responsibilityCenter', required: ['id', 'name'], properties: [
                new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'name', type: 'string'),
            ], type: 'object', nullable: true),
            new OA\Property(property: 'comment', type: 'string', nullable: true),
        ], type: 'object')),
        new OA\Property(property: 'actions', required: ['edit', 'copy', 'delete'], properties: [
            new OA\Property(property: 'edit', type: 'boolean'),
            new OA\Property(property: 'copy', type: 'boolean'),
            new OA\Property(property: 'delete', type: 'boolean'),
        ], type: 'object'),
        new OA\Property(property: 'links', description: 'null — раздел недоступен', required: ['settlementSource', 'settlementCard', 'payroll'], properties: [
            new OA\Property(property: 'settlementSource', type: 'string', nullable: true),
            new OA\Property(property: 'settlementCard', type: 'string', nullable: true),
            new OA\Property(property: 'payroll', type: 'string', nullable: true),
        ], type: 'object'),
    ],
)]
final readonly class DocumentCardResponse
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

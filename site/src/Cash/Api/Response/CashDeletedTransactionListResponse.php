<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'CashDeletedTransactionListResponse',
    required: ['items', 'total', 'page', 'limit'],
    properties: [
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(required: ['id', 'deleted_by', 'deleted_at', 'occurred_at', 'amount', 'currency', 'direction', 'account', 'categories', 'counterparty', 'description', 'transfer_id'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'deleted_by', type: 'string', nullable: true),
            new OA\Property(property: 'deleted_at', type: 'string', format: 'date-time', nullable: true),
            new OA\Property(property: 'occurred_at', type: 'string', format: 'date'),
            new OA\Property(property: 'amount', description: 'Без знака, decimal-строка', type: 'string', example: '85000.00'),
            new OA\Property(property: 'currency', type: 'string', example: 'RUB'),
            new OA\Property(property: 'direction', type: 'string', enum: ['INFLOW', 'OUTFLOW']),
            new OA\Property(property: 'account', type: 'string'),
            new OA\Property(property: 'categories', type: 'array', items: new OA\Items(type: 'string')),
            new OA\Property(property: 'counterparty', type: 'string', nullable: true),
            new OA\Property(property: 'description', type: 'string', nullable: true),
            new OA\Property(property: 'transfer_id', description: 'Нога перевода: восстанавливается вместе с переводом', type: 'string', format: 'uuid', nullable: true),
        ], type: 'object')),
        new OA\Property(property: 'total', type: 'integer'),
        new OA\Property(property: 'page', type: 'integer'),
        new OA\Property(property: 'limit', type: 'integer'),
    ],
)]
final readonly class CashDeletedTransactionListResponse
{
    /** @param list<array{id: string, deleted_at: string|null, deleted_by: string|null, occurred_at: string, amount: string, currency: string, direction: string, account: string, categories: list<string>, counterparty: string|null, description: string|null, transfer_id: string|null}> $items */
    public function __construct(private array $items, private int $total, private int $page, private int $limit)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['items' => $this->items, 'total' => $this->total, 'page' => $this->page, 'limit' => $this->limit];
    }
}

<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use OpenApi\Attributes as OA;

/** Журнал изменений операций ДДС. `diff` — как записан: его формы зависят от автора записи. */
#[OA\Schema(
    schema: 'CashTransactionAuditListResponse',
    required: ['items', 'total', 'page', 'limit'],
    properties: [
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(required: ['id', 'created_at', 'action', 'actor', 'transaction_id', 'diff'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
            new OA\Property(property: 'action', type: 'string', enum: ['CREATE', 'UPDATE', 'SOFT_DELETE', 'DELETE', 'RESTORE']),
            new OA\Property(property: 'actor', description: 'E-mail автора, null — система', type: 'string', nullable: true),
            new OA\Property(property: 'transaction_id', type: 'string'),
            new OA\Property(property: 'diff', type: 'object', nullable: true, additionalProperties: new OA\AdditionalProperties()),
        ], type: 'object')),
        new OA\Property(property: 'total', type: 'integer'),
        new OA\Property(property: 'page', type: 'integer'),
        new OA\Property(property: 'limit', type: 'integer'),
    ],
)]
final readonly class CashTransactionAuditListResponse
{
    /** @param list<array{id: string, created_at: string, action: string, actor: string|null, transaction_id: string, diff: array<string, mixed>|null}> $items */
    public function __construct(private array $items, private int $total, private int $page, private int $limit)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['items' => $this->items, 'total' => $this->total, 'page' => $this->page, 'limit' => $this->limit];
    }
}

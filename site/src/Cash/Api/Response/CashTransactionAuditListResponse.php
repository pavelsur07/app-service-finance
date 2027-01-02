<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use OpenApi\Attributes as OA;

/** Журнал изменений операций ДДС. `diff` — как записан: его формы зависят от автора записи. */
#[OA\Schema(
    schema: 'CashTransactionAuditListResponse',
    required: ['items', 'total', 'page', 'limit', 'actors'],
    properties: [
        new OA\Property(property: 'actors', type: 'array', items: new OA\Items(required: ['id', 'email'], properties: [
            new OA\Property(property: 'id', type: 'string'),
            new OA\Property(property: 'email', type: 'string'),
        ], type: 'object')),
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(required: ['id', 'created_at', 'action', 'actor', 'transaction_id', 'diff', 'operation'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
            new OA\Property(property: 'action', type: 'string', enum: ['CREATE', 'UPDATE', 'SOFT_DELETE', 'DELETE', 'RESTORE']),
            new OA\Property(property: 'actor', description: 'E-mail автора, null — система', type: 'string', nullable: true),
            new OA\Property(property: 'transaction_id', type: 'string'),
            new OA\Property(property: 'operation', required: ['date', 'label', 'amount', 'currency'], properties: [
                new OA\Property(property: 'date', type: 'string', format: 'date'),
                new OA\Property(property: 'label', type: 'string', nullable: true),
                new OA\Property(property: 'amount', type: 'string'),
                new OA\Property(property: 'currency', type: 'string'),
            ], type: 'object', nullable: true),
            new OA\Property(property: 'diff', type: 'object', nullable: true, additionalProperties: new OA\AdditionalProperties()),
        ], type: 'object')),
        new OA\Property(property: 'total', type: 'integer'),
        new OA\Property(property: 'page', type: 'integer'),
        new OA\Property(property: 'limit', type: 'integer'),
    ],
)]
final readonly class CashTransactionAuditListResponse
{
    /**
     * @param list<array<string,mixed>> $items
     * @param list<array{id:string,email:string}> $actors
     */
    public function __construct(private array $items, private int $total, private int $page, private int $limit, private array $actors)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['actors' => $this->actors, 'items' => $this->items, 'total' => $this->total, 'page' => $this->page, 'limit' => $this->limit];
    }
}

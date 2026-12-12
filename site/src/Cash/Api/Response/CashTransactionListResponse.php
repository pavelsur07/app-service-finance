<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'CashTransactionListResponse',
    required: ['items', 'total', 'page', 'limit'],
    properties: [
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(ref: new Model(type: CashTransactionRowResponse::class))),
        new OA\Property(property: 'total', description: 'Число операций по фильтру', type: 'integer'),
        new OA\Property(property: 'page', type: 'integer'),
        new OA\Property(property: 'limit', type: 'integer'),
    ],
)]
final readonly class CashTransactionListResponse
{
    /**
     * @param list<CashTransactionRowResponse> $items
     */
    public function __construct(
        private array $items,
        private int $total,
        private int $page,
        private int $limit,
    ) {
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int, page: int, limit: int}
     */
    public function toArray(): array
    {
        return [
            'items' => array_map(static fn (CashTransactionRowResponse $row): array => $row->toArray(), $this->items),
            'total' => $this->total,
            'page' => $this->page,
            'limit' => $this->limit,
        ];
    }
}

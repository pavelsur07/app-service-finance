<?php

declare(strict_types=1);

namespace App\Deals\Api\Response;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ChargeTypeListResponse',
    required: ['items', 'total', 'page', 'limit'],
    properties: [
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(ref: new Model(type: ChargeTypeRowResponse::class))),
        new OA\Property(property: 'total', description: 'Число типов по фильтру', type: 'integer'),
        new OA\Property(property: 'page', type: 'integer'),
        new OA\Property(property: 'limit', type: 'integer'),
    ],
)]
final readonly class ChargeTypeListResponse
{
    /** @param list<ChargeTypeRowResponse> $items */
    public function __construct(
        private array $items,
        private int $total,
        private int $page,
        private int $limit,
    ) {
    }

    /** @return array{items: list<array{id: string, code: string, name: string, is_active: bool}>, total: int, page: int, limit: int} */
    public function toArray(): array
    {
        return [
            'items' => array_map(static fn (ChargeTypeRowResponse $row): array => $row->toArray(), $this->items),
            'total' => $this->total,
            'page' => $this->page,
            'limit' => $this->limit,
        ];
    }
}

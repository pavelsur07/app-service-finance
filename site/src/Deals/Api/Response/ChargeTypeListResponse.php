<?php

declare(strict_types=1);

namespace App\Deals\Api\Response;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ChargeTypeListResponse',
    required: ['items', 'total', 'page', 'limit', 'counts'],
    properties: [
        new OA\Property(property: 'counts', type: 'object', required: ['active', 'inactive'], properties: [new OA\Property(property: 'active', type: 'integer'), new OA\Property(property: 'inactive', type: 'integer')]),
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(ref: new Model(type: ChargeTypeRowResponse::class))),
        new OA\Property(property: 'total', description: 'Число типов по фильтру', type: 'integer'),
        new OA\Property(property: 'page', type: 'integer'),
        new OA\Property(property: 'limit', type: 'integer'),
    ],
)]
final readonly class ChargeTypeListResponse
{
    /** @param list<ChargeTypeRowResponse> $items
     * @param array{active:int,inactive:int} $counts
     */
    public function __construct(
        private array $items,
        private int $total,
        private int $page,
        private int $limit, private array $counts,
    ) {
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'items' => array_map(static fn (ChargeTypeRowResponse $row): array => $row->toArray(), $this->items),
            'total' => $this->total,
            'page' => $this->page,
            'limit' => $this->limit, 'counts' => $this->counts,
        ];
    }
}

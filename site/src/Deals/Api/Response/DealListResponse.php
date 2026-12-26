<?php

declare(strict_types=1);

namespace App\Deals\Api\Response;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'DealListResponse',
    required: ['items', 'total', 'page', 'limit', 'totals', 'statusCounts'],
    properties: [
        new OA\Property(property: 'totals', type: 'object', additionalProperties: new OA\AdditionalProperties(type: 'string')),
        new OA\Property(property: 'statusCounts', type: 'object', additionalProperties: new OA\AdditionalProperties(type: 'integer')),
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(ref: new Model(type: DealRowResponse::class))),
        new OA\Property(property: 'total', description: 'Число сделок по фильтру', type: 'integer'),
        new OA\Property(property: 'page', type: 'integer'),
        new OA\Property(property: 'limit', type: 'integer'),
    ],
)]
final readonly class DealListResponse
{
    /** @param list<DealRowResponse> $items
     * @param array<string,string> $totals
     * @param array<string,int>    $statusCounts
     */
    public function __construct(
        private array $items,
        private int $total,
        private int $page,
        private int $limit, private array $totals, private array $statusCounts,
    ) {
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'items' => array_map(static fn (DealRowResponse $row): array => $row->toArray(), $this->items),
            'total' => $this->total,
            'page' => $this->page,
            'limit' => $this->limit, 'totals' => $this->totals, 'statusCounts' => $this->statusCounts,
        ];
    }
}

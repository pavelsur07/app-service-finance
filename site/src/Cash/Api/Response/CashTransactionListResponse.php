<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'CashTransactionListResponse',
    required: ['items', 'total', 'page', 'limit', 'unallocated_total', 'totals'],
    properties: [
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(ref: new Model(type: CashTransactionRowResponse::class))),
        new OA\Property(property: 'total', description: 'Число операций по фильтру', type: 'integer'),
        new OA\Property(property: 'unallocated_total', type: 'integer'),
        new OA\Property(property: 'totals', type: 'array', items: new OA\Items(required: ['currency', 'inflow', 'outflow', 'net'], properties: [
            new OA\Property(property: 'currency', type: 'string'),
            new OA\Property(property: 'inflow', type: 'string'),
            new OA\Property(property: 'outflow', type: 'string'),
            new OA\Property(property: 'net', type: 'string'),
        ], type: 'object')),
        new OA\Property(property: 'page', type: 'integer'),
        new OA\Property(property: 'limit', type: 'integer'),
    ],
)]
final readonly class CashTransactionListResponse
{
    /**
     * @param list<CashTransactionRowResponse> $items
     * @param list<array{currency:string,inflow:string,outflow:string,net:string}> $totals
     */
    public function __construct(
        private array $items,
        private int $total,
        private int $page,
        private int $limit,
        private int $unallocatedTotal,
        private array $totals,
    ) {
    }

    /**
     * @return array{items: list<array<string, mixed>>, total:int,page:int,limit:int,unallocated_total:int,totals:list<array{currency:string,inflow:string,outflow:string,net:string}>}
     */
    public function toArray(): array
    {
        return [
            'items' => array_map(static fn (CashTransactionRowResponse $row): array => $row->toArray(), $this->items),
            'totals' => $this->totals,
            'unallocated_total' => $this->unallocatedTotal,
            'total' => $this->total,
            'page' => $this->page,
            'limit' => $this->limit,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\OneC\Api\Response;

use App\Finance\Facade\CustomerInvoiceFacade;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'OneCInvoiceListResponse',
    required: ['items', 'totals', 'total', 'page', 'limit'],
    properties: [
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(ref: new Model(type: OneCInvoiceRowResponse::class))),
        new OA\Property(property: 'totals', description: 'По валютам, до пагинации, без отменённых и непроведённых', type: 'array', items: new OA\Items(
            required: ['currency', 'issued', 'paid', 'outstanding', 'overdue', 'unknown'],
            properties: [
                new OA\Property(property: 'currency', type: 'string'),
                new OA\Property(property: 'issued', type: 'string'),
                new OA\Property(property: 'paid', type: 'string', nullable: true),
                new OA\Property(property: 'outstanding', type: 'string', nullable: true),
                new OA\Property(property: 'overdue', type: 'string', nullable: true),
                new OA\Property(property: 'unknown', description: 'Счетов с неизвестной оплатой: они только в issued', type: 'integer'),
            ],
            type: 'object',
        )),
        new OA\Property(property: 'total', description: 'Число счетов по фильтру', type: 'integer'),
        new OA\Property(property: 'page', type: 'integer'),
        new OA\Property(property: 'limit', type: 'integer'),
    ],
)]
final readonly class OneCInvoiceListResponse
{
    /** @param array{rows: list<array<string, mixed>>, totals: list<array<string, mixed>>, total: int} $registry */
    public function __construct(private array $registry, private int $page)
    {
    }

    /** @return array{items: list<array<string, mixed>>, totals: list<array<string, mixed>>, total: int, page: int, limit: int} */
    public function toArray(): array
    {
        return [
            'items' => array_map(static fn (array $row): array => OneCInvoiceRowResponse::fromDocument($row['data'], $row['cancelled']), $this->registry['rows']),
            'totals' => $this->registry['totals'],
            'total' => $this->registry['total'],
            'page' => $this->page,
            'limit' => CustomerInvoiceFacade::PAGE_SIZE,
        ];
    }
}

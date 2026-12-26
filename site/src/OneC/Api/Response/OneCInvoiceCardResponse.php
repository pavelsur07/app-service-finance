<?php

declare(strict_types=1);

namespace App\OneC\Api\Response;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'OneCInvoiceCardResponse',
    required: ['invoice', 'vat_amount', 'items'],
    properties: [
        new OA\Property(property: 'invoice', ref: new Model(type: OneCInvoiceRowResponse::class)),
        new OA\Property(property: 'vat_amount', type: 'string', nullable: true),
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(
            required: ['line_no', 'name', 'content', 'unit', 'quantity', 'price', 'amount', 'vat_rate', 'vat_amount'],
            properties: [
                new OA\Property(property: 'line_no', type: 'integer'),
                new OA\Property(property: 'name', type: 'string', nullable: true),
                new OA\Property(property: 'content', type: 'string', nullable: true),
                new OA\Property(property: 'unit', type: 'string', nullable: true),
                new OA\Property(property: 'quantity', type: 'string', nullable: true),
                new OA\Property(property: 'price', type: 'string', nullable: true),
                new OA\Property(property: 'amount', type: 'string', nullable: true),
                new OA\Property(property: 'vat_rate', type: 'string', nullable: true),
                new OA\Property(property: 'vat_amount', type: 'string', nullable: true),
            ],
            type: 'object',
        )),
    ],
)]
final readonly class OneCInvoiceCardResponse
{
    /** @param array{cancelled: bool, data: array<string, mixed>} $invoice */
    public function __construct(private array $invoice)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $doc = $this->invoice['data'];

        return [
            'invoice' => OneCInvoiceRowResponse::fromDocument($doc, $this->invoice['cancelled']),
            'vat_amount' => $doc['vat_amount'] ?? null,
            'items' => array_map(static fn (array $item): array => [
                'line_no' => $item['line_no'],
                'name' => $item['nomenclature']['name'] ?? null,
                'content' => $item['content'] ?? null,
                'unit' => $item['unit']['name'] ?? null,
                'quantity' => $item['quantity'] ?? null,
                'price' => $item['price'] ?? null,
                'amount' => $item['amount'] ?? null,
                'vat_rate' => $item['vat_rate'] ?? null,
                'vat_amount' => $item['vat_amount'] ?? null,
            ], $doc['items']),
        ];
    }
}

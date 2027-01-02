<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Entity\Transfer\CashTransfer;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'CashDeletedTransferListResponse',
    required: ['items', 'total', 'page', 'limit'],
    properties: [
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(required: ['id', 'deleted_by', 'deleted_at', 'occurred_at', 'source', 'target'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'deleted_by', type: 'string', nullable: true),
            new OA\Property(property: 'deleted_at', type: 'string', format: 'date-time', nullable: true),
            new OA\Property(property: 'occurred_at', type: 'string', format: 'date'),
            new OA\Property(property: 'source', ref: new Model(type: CashTransferSide::class)),
            new OA\Property(property: 'target', ref: new Model(type: CashTransferSide::class)),
        ], type: 'object')),
        new OA\Property(property: 'total', type: 'integer'),
        new OA\Property(property: 'page', type: 'integer'),
        new OA\Property(property: 'limit', type: 'integer'),
    ],
)]
final readonly class CashDeletedTransferListResponse
{
    /**
     * @param list<CashTransfer> $transfers
     * @param array<string,string> $authors
     */
    public function __construct(private array $transfers, private int $total, private int $page, private int $limit, private array $authors)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'items' => array_map(fn (CashTransfer $transfer): array => [
                'id' => $transfer->getId(),
                'deleted_by' => $this->authors[(string) $transfer->getSourceTransaction()->getId()] ?? null,
                'deleted_at' => $transfer->getDeletedAt()?->format(\DATE_ATOM),
                'occurred_at' => $transfer->getSourceTransaction()->getOccurredAt()->format('Y-m-d'),
                'source' => (new CashTransferSide($transfer->getSourceTransaction()))->toArray(),
                'target' => (new CashTransferSide($transfer->getTargetTransaction()))->toArray(),
            ], $this->transfers),
            'total' => $this->total,
            'page' => $this->page,
            'limit' => $this->limit,
        ];
    }
}

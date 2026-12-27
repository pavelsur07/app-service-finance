<?php

declare(strict_types=1);

namespace App\Deals\Api\Response;

use App\Deals\Enum\DealChannel;
use App\Deals\Enum\DealStatus;
use OpenApi\Attributes as OA;

/** Строка реестра сделок для острова; маржу считает сервер. */
#[OA\Schema(
    schema: 'DealRowResponse',
    required: ['id', 'number', 'title', 'recognized_at', 'channel', 'status', 'total_amount', 'total_direct_cost', 'margin', 'type', 'itemCount', 'counterparty'],
    properties: [
        new OA\Property(property: 'type', type: 'string'),
        new OA\Property(property: 'itemCount', type: 'integer'),
        new OA\Property(property: 'counterparty', type: 'object', nullable: true, required: ['id', 'name'], properties: [new OA\Property(property: 'id', type: 'string'), new OA\Property(property: 'name', type: 'string')]),
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'number', type: 'string'),
        new OA\Property(property: 'title', type: 'string', nullable: true),
        new OA\Property(property: 'recognized_at', type: 'string', format: 'date'),
        new OA\Property(property: 'channel', type: 'string', enum: [DealChannel::SHOP->value, DealChannel::RETAIL->value, DealChannel::WHOLESALE->value, DealChannel::SERVICES->value, DealChannel::OTHER->value]),
        new OA\Property(property: 'status', type: 'string', enum: [DealStatus::DRAFT->value, DealStatus::CONFIRMED->value, DealStatus::CANCELLED->value]),
        new OA\Property(property: 'total_amount', description: 'decimal-строка', type: 'string', example: '85000.00'),
        new OA\Property(property: 'total_direct_cost', description: 'decimal-строка', type: 'string', example: '60000.00'),
        new OA\Property(property: 'margin', description: 'Сумма минус прямые расходы, decimal-строка', type: 'string', example: '25000.00'),
    ],
)]
final readonly class DealRowResponse
{
    /** @param array<string,mixed> $values */
    private function __construct(private array $values)
    {
    }

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        $party = null === $row['party_id'] ? null : ['id' => $row['party_id'], 'name' => $row['party_name']];
        $count = (int) $row['item_count'];
        unset($row['party_id'],$row['party_name'],$row['item_count']);
        $type = $row['type'];
        unset($row['type']);

        return new self($row + ['margin' => bcsub($row['total_amount'], $row['total_direct_cost'], 2), 'type' => $type, 'itemCount' => $count, 'counterparty' => $party]);
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return $this->values;
    }
}

<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Api\Response;

use App\MarketplaceSalesPlan\Application\DTO\SalesPlanImportResult;
use OpenApi\Attributes as OA;

/** Сколько дней плана записано: новых, изменённых, удалённых. */
#[OA\Schema(
    schema: 'SalesPlanChangesResponse',
    required: ['created', 'changed', 'deleted'],
    properties: [
        new OA\Property(property: 'created', type: 'integer'),
        new OA\Property(property: 'changed', type: 'integer'),
        new OA\Property(property: 'deleted', type: 'integer'),
    ],
)]
final readonly class SalesPlanChangesResponse
{
    public function __construct(private SalesPlanImportResult $result)
    {
    }

    /** @return array{created: int, changed: int, deleted: int} */
    public function toArray(): array
    {
        return ['created' => $this->result->count('new'), 'changed' => $this->result->count('changed'), 'deleted' => $this->result->count('deleted')];
    }
}

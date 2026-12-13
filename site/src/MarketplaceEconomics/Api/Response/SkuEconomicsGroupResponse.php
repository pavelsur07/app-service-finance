<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Api\Response;

use App\MarketplaceEconomics\Application\DTO\SkuEconomicsGroup;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'SkuEconomicsGroupResponse',
    required: ['id', 'name', 'listings', 'metrics'],
    properties: [
        new OA\Property(property: 'id', description: 'id категории или тега; «Без категории» / «Без тегов» — null', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'name', type: 'string'),
        new OA\Property(property: 'listings', description: 'Число листингов группы', type: 'integer'),
        new OA\Property(property: 'metrics', ref: new Model(type: SkuEconomicsMetricsResponse::class)),
    ],
)]
final readonly class SkuEconomicsGroupResponse
{
    public function __construct(private SkuEconomicsGroup $group)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->group->id,
            'name' => $this->group->name,
            'listings' => \count($this->group->rows),
            'metrics' => (new SkuEconomicsMetricsResponse($this->group->current))->toArray(),
        ];
    }
}

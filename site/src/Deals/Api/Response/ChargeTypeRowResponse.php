<?php

declare(strict_types=1);

namespace App\Deals\Api\Response;

use App\Deals\Entity\ChargeType;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ChargeTypeRowResponse',
    required: ['id', 'code', 'name', 'is_active', 'kind'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'code', type: 'string'),
        new OA\Property(property: 'name', type: 'string'),
        new OA\Property(property: 'kind', type: 'string', enum: ['goods', 'material', 'service']),
        new OA\Property(property: 'is_active', description: 'Отключённый тип нельзя выбрать в сделке', type: 'boolean'),
    ],
)]
final readonly class ChargeTypeRowResponse
{
    private function __construct(
        private string $id,
        private string $code,
        private string $name,
        private bool $isActive, private string $kind,
    ) {
    }

    public static function fromChargeType(ChargeType $chargeType): self
    {
        return new self((string) $chargeType->getId(), $chargeType->getCode(), $chargeType->getName(), $chargeType->isActive(), $chargeType->getKind()->value);
    }

    /** @return array{id: string, code: string, name: string, is_active: bool, kind:string} */
    public function toArray(): array
    {
        return ['id' => $this->id, 'code' => $this->code, 'name' => $this->name, 'is_active' => $this->isActive, 'kind' => $this->kind];
    }
}

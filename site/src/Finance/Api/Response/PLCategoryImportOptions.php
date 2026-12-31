<?php

declare(strict_types=1);

namespace App\Finance\Api\Response;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['sources', 'universal', 'profileLabel', 'origin'])]
final readonly class PLCategoryImportOptions
{
    /**
     * @param list<array{id: string, name: string}> $sources другие компании пользователя
     * @param bool $universal профиль «Базовый»: ему доступны статьи маркетплейса
     * @param array{profileLabel: string, marketplace: bool, appliedAt: string}|null $origin последнее применение шаблона; null — не записано
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(required: ['id', 'name'], properties: [
            new OA\Property(property: 'id', type: 'string'),
            new OA\Property(property: 'name', type: 'string'),
        ], type: 'object'))]
        public array $sources,
        public bool $universal,
        public string $profileLabel,
        #[OA\Property(required: ['profileLabel', 'marketplace', 'appliedAt'], properties: [
            new OA\Property(property: 'profileLabel', type: 'string'),
            new OA\Property(property: 'marketplace', type: 'boolean'),
            new OA\Property(property: 'appliedAt', type: 'string', format: 'date'),
        ], type: 'object', nullable: true)]
        public ?array $origin,
    ) {
    }
}

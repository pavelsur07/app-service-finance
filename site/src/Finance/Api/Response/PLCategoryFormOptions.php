<?php

declare(strict_types=1);

namespace App\Finance\Api\Response;

use App\Finance\Enum\PLCategoryType;
use App\Finance\Enum\PLFlow;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['parents', 'variables', 'parentId'])]
final readonly class PLCategoryFormOptions
{
    /**
     * @param list<array{id: string, name: string, level: int}> $parents возможные родители в порядке обхода дерева
     * @param list<array{name: string, code: string, type: PLCategoryType, flow: PLFlow}> $variables статьи с кодом — для вставки в формулу
     * @param string|null $parentId родитель, подставленный из запроса «Добавить вложенную»
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(required: ['id', 'name', 'level'], properties: [
            new OA\Property(property: 'id', type: 'string'),
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'level', type: 'integer'),
        ], type: 'object'))]
        public array $parents,
        #[OA\Property(type: 'array', items: new OA\Items(required: ['name', 'code', 'type', 'flow'], properties: [
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'code', type: 'string'),
            new OA\Property(property: 'type', type: 'string', enum: PLCategoryType::class),
            new OA\Property(property: 'flow', type: 'string', enum: PLFlow::class),
        ], type: 'object'))]
        public array $variables,
        public ?string $parentId,
    ) {
    }
}

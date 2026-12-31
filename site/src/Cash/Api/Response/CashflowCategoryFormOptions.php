<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['parents', 'plCategories', 'parentId'])]
final readonly class CashflowCategoryFormOptions
{
    /**
     * @param list<array{id: string, name: string, flow: string, level: int, parentId: string|null}> $parents возможные родители в порядке обхода дерева
     * @param list<array{id: string, name: string, level: int}> $plCategories
     * @param string|null $parentId родитель, подставленный из запроса «Добавить вложенную»
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(required: ['id', 'name', 'flow', 'level', 'parentId'], properties: [
            new OA\Property(property: 'id', type: 'string'),
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'flow', type: 'string', enum: ['in', 'out', 'both']),
            new OA\Property(property: 'level', type: 'integer'),
            new OA\Property(property: 'parentId', type: 'string', nullable: true),
        ], type: 'object'))]
        public array $parents,
        #[OA\Property(type: 'array', items: new OA\Items(required: ['id', 'name', 'level'], properties: [
            new OA\Property(property: 'id', type: 'string'),
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'level', type: 'integer'),
        ], type: 'object'))]
        public array $plCategories,
        public ?string $parentId,
    ) {
    }
}

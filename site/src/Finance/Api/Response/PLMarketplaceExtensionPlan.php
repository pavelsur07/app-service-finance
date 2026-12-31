<?php

declare(strict_types=1);

namespace App\Finance\Api\Response;

use App\Finance\Application\DTO\ExtendPLTreeResult;
use App\Finance\Application\DTO\PLFormulaChange;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['empty', 'plan', 'formulaChanges'])]
final readonly class PLMarketplaceExtensionPlan
{
    /**
     * @param bool $empty добавлять нечего
     * @param list<array{name: string, from: string, to: string}> $formulaChanges итоги, формулы которых заменятся
     */
    public function __construct(
        public bool $empty,
        public PLCategoryImportPlan $plan,
        #[OA\Property(type: 'array', items: new OA\Items(required: ['name', 'from', 'to'], properties: [
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'from', type: 'string'),
            new OA\Property(property: 'to', type: 'string'),
        ], type: 'object'))]
        public array $formulaChanges,
    ) {
    }

    public static function fromResult(ExtendPLTreeResult $result): self
    {
        return new self(
            $result->isEmpty(),
            PLCategoryImportPlan::fromResult($result->import),
            array_map(static fn (PLFormulaChange $change): array => ['name' => $change->name, 'from' => $change->from, 'to' => $change->to], $result->formulaChanges),
        );
    }
}

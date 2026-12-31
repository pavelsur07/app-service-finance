<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Application\DTO\CashflowGroupChartSyncPlan;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['source', 'headName', 'empty', 'headCodes', 'bind', 'create', 'conflicts', 'unmatched', 'freeCodes'])]
final readonly class CashflowGroupChartPlan
{
    /**
     * @param string|null $headName головная компания, если эталон — её дерево
     * @param bool $empty автоматических изменений нет
     * @param int $headCodes статьи головной компании, которые получат код
     * @param list<string> $bind
     * @param list<string> $create
     * @param list<string> $conflicts
     * @param list<array{id: string, path: string}> $unmatched статьи компании без кода
     * @param list<array{code: string, path: string}> $freeCodes
     */
    public function __construct(
        #[OA\Property(type: 'string', enum: ['core', 'head'])]
        public string $source,
        public ?string $headName,
        public bool $empty,
        public int $headCodes,
        public array $bind,
        public array $create,
        public array $conflicts,
        #[OA\Property(type: 'array', items: new OA\Items(required: ['id', 'path'], properties: [
            new OA\Property(property: 'id', type: 'string'),
            new OA\Property(property: 'path', type: 'string'),
        ], type: 'object'))]
        public array $unmatched,
        #[OA\Property(type: 'array', items: new OA\Items(required: ['code', 'path'], properties: [
            new OA\Property(property: 'code', type: 'string'),
            new OA\Property(property: 'path', type: 'string'),
        ], type: 'object'))]
        public array $freeCodes,
    ) {
    }

    public static function fromPlan(CashflowGroupChartSyncPlan $plan, ?string $headName): self
    {
        return new self(
            $plan->source,
            'head' === $plan->source ? $headName ?? $plan->headCompanyId : null,
            $plan->isEmpty(),
            $plan->headCodes,
            $plan->bind,
            $plan->create,
            $plan->conflicts,
            array_map(static fn (string $id, string $path): array => ['id' => $id, 'path' => $path], array_keys($plan->unmatched), array_values($plan->unmatched)),
            array_map(static fn (int|string $code, string $path): array => ['code' => (string) $code, 'path' => $path], array_keys($plan->freeCodes), array_values($plan->freeCodes)),
        );
    }
}

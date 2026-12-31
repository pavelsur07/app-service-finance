<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Application\DTO\CashflowCategoryImportPlan;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['fileName', 'errors', 'created', 'updated', 'unchanged', 'payload', 'newIds', 'fingerprint'])]
final readonly class CashflowCategoryImportPreview
{
    /**
     * @param list<string> $errors файл отклонён целиком, если список не пуст
     * @param list<array{path: string, code: string|null}> $created
     * @param list<array{path: string, changes: list<array{label: string, from: string, to: string}>}> $updated
     * @param string $payload содержимое файла: возвращается при применении вместе с newIds и fingerprint
     * @param list<string> $newIds
     */
    public function __construct(
        public string $fileName,
        public array $errors,
        #[OA\Property(type: 'array', items: new OA\Items(required: ['path', 'code'], properties: [
            new OA\Property(property: 'path', type: 'string'),
            new OA\Property(property: 'code', type: 'string', nullable: true),
        ], type: 'object'))]
        public array $created,
        #[OA\Property(type: 'array', items: new OA\Items(required: ['path', 'changes'], properties: [
            new OA\Property(property: 'path', type: 'string'),
            new OA\Property(property: 'changes', type: 'array', items: new OA\Items(required: ['label', 'from', 'to'], properties: [
                new OA\Property(property: 'label', type: 'string'),
                new OA\Property(property: 'from', type: 'string'),
                new OA\Property(property: 'to', type: 'string'),
            ], type: 'object')),
        ], type: 'object'))]
        public array $updated,
        public int $unchanged,
        public string $payload,
        public array $newIds,
        public string $fingerprint,
    ) {
    }

    public static function fromPlan(string $fileName, string $payload, CashflowCategoryImportPlan $plan): self
    {
        return new self(
            $fileName,
            $plan->errors,
            array_map(static fn (array $item): array => ['path' => $item['path'], 'code' => $item['values']['code']], $plan->created()),
            array_map(static fn (array $item): array => ['path' => $item['path'], 'changes' => $item['changes']], $plan->updated()),
            $plan->unchangedCount,
            $payload,
            $plan->newIds,
            $plan->fingerprint,
        );
    }
}

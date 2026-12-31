<?php

declare(strict_types=1);

namespace App\Finance\Api\Response;

use App\Finance\Application\DTO\ImportPLCategoryTreeFieldChange;
use App\Finance\Application\DTO\ImportPLCategoryTreeResult;
use App\Finance\Application\DTO\ImportPLCategoryTreeRow;
use App\Finance\Application\DTO\ImportPLCategoryTreeSimilarRow;
use OpenApi\Attributes as OA;

/** Что импорт запишет в одном режиме. */
#[OA\Schema(required: ['created', 'updated', 'unchanged', 'unresolvedFormulaCodes', 'similar', 'skippedWithSimilar', 'fingerprint'])]
final readonly class PLCategoryImportPlan
{
    /**
     * @param list<array{path: string, code: string|null}> $created
     * @param list<array{path: string, code: string|null, changes: list<array{field: string, label: string, from: string, to: string, affectsReport: bool}>}> $updated
     * @param list<string> $unresolvedFormulaCodes обозначения в формулах, которых в компании не будет
     * @param list<array{path: string, code: string|null, existingName: string}> $similar не создаются: у компании есть похожая статья
     * @param list<array{path: string, code: string|null}> $skippedWithSimilar не создаются вместе с похожими
     * @param string $fingerprint возвращается при применении
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(required: ['path', 'code'], properties: [
            new OA\Property(property: 'path', type: 'string'),
            new OA\Property(property: 'code', type: 'string', nullable: true),
        ], type: 'object'))]
        public array $created,
        #[OA\Property(type: 'array', items: new OA\Items(required: ['path', 'code', 'changes'], properties: [
            new OA\Property(property: 'path', type: 'string'),
            new OA\Property(property: 'code', type: 'string', nullable: true),
            new OA\Property(property: 'changes', type: 'array', items: new OA\Items(required: ['field', 'label', 'from', 'to', 'affectsReport'], properties: [
                new OA\Property(property: 'field', type: 'string'),
                new OA\Property(property: 'label', type: 'string'),
                new OA\Property(property: 'from', type: 'string'),
                new OA\Property(property: 'to', type: 'string'),
                new OA\Property(property: 'affectsReport', type: 'boolean'),
            ], type: 'object')),
        ], type: 'object'))]
        public array $updated,
        public int $unchanged,
        public array $unresolvedFormulaCodes,
        #[OA\Property(type: 'array', items: new OA\Items(required: ['path', 'code', 'existingName'], properties: [
            new OA\Property(property: 'path', type: 'string'),
            new OA\Property(property: 'code', type: 'string', nullable: true),
            new OA\Property(property: 'existingName', type: 'string'),
        ], type: 'object'))]
        public array $similar,
        #[OA\Property(type: 'array', items: new OA\Items(required: ['path', 'code'], properties: [
            new OA\Property(property: 'path', type: 'string'),
            new OA\Property(property: 'code', type: 'string', nullable: true),
        ], type: 'object'))]
        public array $skippedWithSimilar,
        public string $fingerprint,
    ) {
    }

    public static function fromResult(ImportPLCategoryTreeResult $result): self
    {
        $row = static fn (ImportPLCategoryTreeRow $row): array => ['path' => $row->path, 'code' => $row->code];

        return new self(
            array_values(array_map($row, $result->created)),
            array_values(array_map(static fn (ImportPLCategoryTreeRow $item): array => $row($item) + ['changes' => array_map(
                static fn (ImportPLCategoryTreeFieldChange $change): array => ['field' => $change->field, 'label' => $change->label, 'from' => $change->from, 'to' => $change->to, 'affectsReport' => $change->affectsReport],
                $item->changes,
            )], $result->updated)),
            $result->unchangedCount,
            $result->unresolvedFormulaCodes,
            array_map(static fn (ImportPLCategoryTreeSimilarRow $item): array => ['path' => $item->path, 'code' => $item->code, 'existingName' => $item->existingName], $result->similar),
            array_map($row, $result->skippedWithSimilar),
            $result->fingerprint,
        );
    }
}

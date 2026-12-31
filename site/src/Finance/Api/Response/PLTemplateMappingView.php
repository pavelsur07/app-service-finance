<?php

declare(strict_types=1);

namespace App\Finance\Api\Response;

use App\Finance\Application\DTO\PLTemplateMapping;
use App\Finance\Application\DTO\PLTemplateMappingCandidate;
use App\Finance\Application\DTO\PLTemplateMappingRow;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['profileLabel', 'matchedCount', 'templateCount', 'rows'])]
final readonly class PLTemplateMappingView
{
    /**
     * @param int $matchedCount статей шаблона, которые уже есть у компании по коду
     * @param list<array{code: string, path: string, candidates: list<array{id: string, path: string}>, suggestedId: string|null}> $rows несопоставленные статьи шаблона
     */
    public function __construct(
        public string $profileLabel,
        public int $matchedCount,
        public int $templateCount,
        #[OA\Property(type: 'array', items: new OA\Items(required: ['code', 'path', 'candidates', 'suggestedId'], properties: [
            new OA\Property(property: 'code', type: 'string'),
            new OA\Property(property: 'path', type: 'string'),
            new OA\Property(property: 'candidates', type: 'array', items: new OA\Items(required: ['id', 'path'], properties: [
                new OA\Property(property: 'id', type: 'string'),
                new OA\Property(property: 'path', type: 'string'),
            ], type: 'object')),
            new OA\Property(property: 'suggestedId', type: 'string', nullable: true),
        ], type: 'object'))]
        public array $rows,
    ) {
    }

    public static function fromMapping(string $profileLabel, PLTemplateMapping $mapping): self
    {
        return new self($profileLabel, $mapping->matchedCount, $mapping->templateCount, array_map(static fn (PLTemplateMappingRow $row): array => [
            'code' => $row->code,
            'path' => $row->path,
            'candidates' => array_map(static fn (PLTemplateMappingCandidate $item): array => ['id' => $item->id, 'path' => $item->path], $row->candidates),
            'suggestedId' => $row->suggestedId,
        ], $mapping->rows));
    }
}

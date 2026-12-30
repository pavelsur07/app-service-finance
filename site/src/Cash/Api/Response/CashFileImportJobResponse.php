<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Entity\Import\CashFileImportJob;
use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'CashFileImportJobResponse', required: ['id', 'file_name', 'status', 'import_log_id', 'created', 'updated', 'update_conflicts', 'already_present', 'creation_conflicts', 'plan'], properties: [
    new OA\Property(property: 'id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'file_name', type: 'string'),
    new OA\Property(property: 'status', type: 'string', enum: ['queued', 'processing', 'done', 'failed']),
    new OA\Property(property: 'import_log_id', type: 'string', format: 'uuid', nullable: true),
    new OA\Property(property: 'created', type: 'integer'),
    new OA\Property(property: 'updated', description: 'Обновлено описаний', type: 'integer'),
    new OA\Property(property: 'update_conflicts', type: 'integer'),
    new OA\Property(property: 'already_present', description: 'Появились после предпросмотра', type: 'integer'),
    new OA\Property(property: 'creation_conflicts', type: 'integer'),
    new OA\Property(property: 'plan', description: 'null — задание ещё идёт или подробный план недоступен', required: ['unchanged', 'not_selected', 'conflict', 'invalid'], properties: [
        new OA\Property(property: 'unchanged', type: 'integer'),
        new OA\Property(property: 'not_selected', description: 'Обновления, которые не выбрали', type: 'integer'),
        new OA\Property(property: 'conflict', type: 'integer'),
        new OA\Property(property: 'invalid', type: 'integer'),
    ], type: 'object', nullable: true),
])]
final readonly class CashFileImportJobResponse
{
    /** @param array<string, int>|null $summary */
    public function __construct(private CashFileImportJob $job, private ?array $summary)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $options = $this->job->getOptions();
        $list = static fn (string $key): array => is_array($options[$key] ?? null) ? $options[$key] : [];
        $finished = array_count_values(array_filter($list('description_finished'), is_string(...)));
        $present = $options['creation_already_present'] ?? 0;

        return [
            'id' => (string) $this->job->getId(),
            'file_name' => $this->job->getFilename(),
            'status' => $this->job->getStatus(),
            'import_log_id' => $this->job->getImportLog()?->getId(),
            'created' => $this->job->getImportLog()?->getCreatedCount() ?? 0,
            'updated' => $finished['updated'] ?? 0,
            'update_conflicts' => $finished['conflict'] ?? 0,
            'already_present' => is_int($present) ? $present : 0,
            'creation_conflicts' => count($list('creation_conflicts')),
            'plan' => null === $this->summary ? null : [
                'unchanged' => $this->summary['unchanged'],
                'not_selected' => max(0, $this->summary['update_description'] - count($list('selected_descriptions'))),
                'conflict' => $this->summary['conflict'],
                'invalid' => $this->summary['invalid'],
            ],
        ];
    }
}

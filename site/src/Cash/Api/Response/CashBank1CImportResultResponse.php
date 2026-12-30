<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Entity\Import\ImportLog;
use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'CashBank1CImportResultResponse', required: ['import_log_id', 'file_name', 'account_name', 'created', 'duplicates', 'errors', 'min_date', 'max_date'], properties: [
    new OA\Property(property: 'import_log_id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'file_name', type: 'string', nullable: true),
    new OA\Property(property: 'account_name', type: 'string'),
    new OA\Property(property: 'created', type: 'integer'),
    new OA\Property(property: 'duplicates', type: 'integer'),
    new OA\Property(property: 'errors', type: 'integer'),
    new OA\Property(property: 'min_date', type: 'string', format: 'date', nullable: true),
    new OA\Property(property: 'max_date', type: 'string', format: 'date', nullable: true),
])]
final readonly class CashBank1CImportResultResponse
{
    /** @param array<string, mixed> $summary */
    public function __construct(private ImportLog $log, private string $accountName, private array $summary)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $date = fn (string $key): ?string => ($this->summary[$key] ?? null) instanceof \DateTimeInterface ? $this->summary[$key]->format('Y-m-d') : null;
        $count = fn (string $key): int => is_int($this->summary[$key] ?? null) ? $this->summary[$key] : 0;

        return [
            'import_log_id' => $this->log->getId(),
            'file_name' => $this->log->getFileName(),
            'account_name' => $this->accountName,
            'created' => $count('created'),
            'duplicates' => $count('duplicates'),
            'errors' => $count('errors'),
            'min_date' => $date('minDate'),
            'max_date' => $date('maxDate'),
        ];
    }
}

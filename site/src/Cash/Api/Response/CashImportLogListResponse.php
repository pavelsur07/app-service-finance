<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Entity\Import\ImportLog;
use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'CashImportLogListResponse', required: ['items', 'total', 'page', 'limit'], properties: [
    new OA\Property(property: 'items', type: 'array', items: new OA\Items(required: ['id', 'started_at', 'finished_at', 'source', 'file_name', 'created', 'matched', 'duplicates', 'skipped', 'errors', 'preview'], properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'started_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'finished_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'source', type: 'string', example: 'bank1c'),
        new OA\Property(property: 'file_name', type: 'string', nullable: true),
        new OA\Property(property: 'created', type: 'integer'),
        new OA\Property(property: 'matched', description: 'Уже были', type: 'integer'),
        new OA\Property(property: 'duplicates', description: 'Пропущено дублей', type: 'integer'),
        new OA\Property(property: 'skipped', description: 'Пропущено строк', type: 'integer'),
        new OA\Property(property: 'errors', type: 'integer'),
        new OA\Property(property: 'preview', description: 'Предпросмотр: операции не записаны', type: 'boolean'),
    ], type: 'object')),
    new OA\Property(property: 'total', type: 'integer'),
    new OA\Property(property: 'page', type: 'integer'),
    new OA\Property(property: 'limit', type: 'integer'),
])]
final readonly class CashImportLogListResponse
{
    /** @param list<ImportLog> $logs */
    public function __construct(private array $logs, private int $total, private int $page, private int $limit)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'items' => array_map(static fn (ImportLog $log): array => [
                'id' => $log->getId(),
                'started_at' => self::local($log->getStartedAt()),
                'finished_at' => null === $log->getFinishedAt() ? null : self::local($log->getFinishedAt()),
                'source' => $log->getSource(),
                'file_name' => $log->getFileName(),
                'created' => $log->getCreatedCount(),
                'matched' => $log->getMatchedCount(),
                'duplicates' => $log->getSkippedDuplicates(),
                'skipped' => $log->getSkippedCount(),
                'errors' => $log->getErrorsCount(),
                'preview' => $log->isPreview(),
            ], $this->logs),
            'total' => $this->total,
            'page' => $this->page,
            'limit' => $this->limit,
        ];
    }

    /** В колонке без пояса лежит UTC (`ImportLogger`), Doctrine читает её как время приложения. */
    private static function local(\DateTimeImmutable $stored): string
    {
        return (new \DateTimeImmutable($stored->format('Y-m-d H:i:s'), new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format(\DATE_ATOM);
    }
}

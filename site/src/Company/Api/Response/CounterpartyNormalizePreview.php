<?php

declare(strict_types=1);

namespace App\Company\Api\Response;

use App\Company\Application\DTO\CounterpartyDisplayNameRefreshResult;
use OpenApi\Attributes as OA;

/** «Нормализовать названия»: что изменится. */
final readonly class CounterpartyNormalizePreview
{
    /**
     * @param int $processed ждут пересчёта, в том числе без видимых изменений
     * @param int $becameUnrecognised вернутся к исходному названию (входят в changed)
     * @param list<array{before: string, after: string}> $samples не больше samplesLimit
     */
    public function __construct(
        public int $processed,
        public int $changed,
        public int $unchanged,
        public int $becameUnrecognised,
        #[OA\Property(type: 'array', items: new OA\Items(required: ['before', 'after'], properties: [
            new OA\Property(property: 'before', type: 'string'),
            new OA\Property(property: 'after', type: 'string'),
        ], type: 'object'))]
        public array $samples,
        public int $samplesLimit,
    ) {
    }

    public static function of(CounterpartyDisplayNameRefreshResult $result, int $samplesLimit): self
    {
        return new self(
            $result->processed,
            $result->changed,
            $result->unchanged,
            $result->becameUnrecognised,
            array_map(static fn (array $row): array => ['before' => $row['before'] ?? $row['raw'], 'after' => $row['after']], $result->changedSamples),
            $samplesLimit,
        );
    }
}

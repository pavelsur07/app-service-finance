<?php

declare(strict_types=1);

namespace App\Finance\Api\Response;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['documents', 'operations', 'income', 'expense', 'result', 'hasUnconverted', 'others'])]
final readonly class DocumentJournalTotals
{
    /**
     * @param list<\App\Finance\DTO\DocumentCurrencyTotalsDTO> $others
     */
    public function __construct(
        public int $documents,
        public int $operations,
        public string $income,
        public string $expense,
        public string $result,
        public bool $hasUnconverted,
        public array $others,
    ) {
    }
}

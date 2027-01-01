<?php

declare(strict_types=1);

namespace App\Finance\Application\DTO;

use App\Finance\Enum\PLDocumentSource;

/** Действующий документ ОПиУ как основание начисления в Балансе. */
final readonly class AccrualDocument
{
    /** @param list<AccrualLine> $lines */
    public function __construct(
        public string $id,
        public string $date,
        public ?PLDocumentSource $source,
        public ?string $cashTransactionId,
        public ?string $issue,
        public array $lines,
    ) {
    }
}

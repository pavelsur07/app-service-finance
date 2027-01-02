<?php

declare(strict_types=1);

namespace App\Finance\Application\DTO;

use App\Finance\Enum\PLDocumentSource;

/** Действующий документ ОПиУ как основание начисления в Балансе. */
final readonly class AccrualDocument
{
    /**
     * @param string|null $issue что исправить в документе; строк тогда нет
     * @param list<AccrualLine> $lines
     * @param string|null $manual почему документ не проводится автоматически; строки показывают его сумму
     * @param bool $partial сумма ручного документа известна не полностью
     */
    public function __construct(
        public string $id,
        public string $date,
        public ?PLDocumentSource $source,
        public ?string $cashTransactionId,
        public ?string $issue,
        public array $lines,
        public ?string $manual = null,
        public bool $partial = false,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

final readonly class CashTransactionAutoRuleProvenance
{
    /**
     * @param array<string, bool> $autoAssignedFields
     * @param array<string, ?string> $sources
     */
    public function __construct(private array $autoAssignedFields, private array $sources = [])
    {
    }

    public function source(string $field): ?string
    {
        return $this->sources[$field] ?? null;
    }

    public function isAutoAssigned(string $field): bool
    {
        return true === ($this->autoAssignedFields[$field] ?? false);
    }
}

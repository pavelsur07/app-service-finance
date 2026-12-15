<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

final readonly class CashRuleCandidateEvidence
{
    /** @param list<array{id: string, date: string, category: string}> $mistakes */
    public function __construct(
        public string $reason,
        public string $trainingFrom,
        public string $checkingFrom,
        public string $checkingTo,
        public int $matches,
        public int $counterexamples,
        public array $mistakes,
    ) {
    }

    public function accuracy(): ?float
    {
        return 0 === $this->matches ? null : round(100 * ($this->matches - $this->counterexamples) / $this->matches, 1);
    }
}

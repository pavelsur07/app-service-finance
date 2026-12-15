<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

final readonly class CashRuleCandidateEvidence
{
    /**
     * @param list<array{id: string, date: string, category: string}> $mistakes
     * @param array<string, int> $mistakesByCategory
     */
    public function __construct(
        public string $reason,
        public string $trainingFrom,
        public string $checkingFrom,
        public string $checkingTo,
        public int $matches,
        public int $counterexamples,
        public array $mistakes,
        public array $mistakesByCategory,
    ) {
    }

    public function trainingTo(): string
    {
        return (new \DateTimeImmutable($this->checkingFrom))->modify('-1 day')->format('Y-m-d');
    }

    public function correct(): int
    {
        return $this->matches - $this->counterexamples;
    }

    public function accuracy(): ?float
    {
        return 0 === $this->matches ? null : round(100 * $this->correct() / $this->matches, 1);
    }
}

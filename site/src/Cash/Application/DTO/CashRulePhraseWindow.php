<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

final readonly class CashRulePhraseWindow
{
    public function __construct(public string $trainingFrom, public string $checkingFrom, public string $checkingTo)
    {
    }

    public static function forBudget(\DateTimeImmutable $today, int $lookbackDays): self
    {
        $checkingDays = max(1, min(30, intdiv($lookbackDays, 4)));

        return new self(
            $today->modify('-'.$lookbackDays.' days')->format('Y-m-d'),
            $today->modify('-'.($checkingDays - 1).' days')->format('Y-m-d'),
            $today->format('Y-m-d'),
        );
    }

    public function trainingTo(): string
    {
        return (new \DateTimeImmutable($this->checkingFrom))->modify('-1 day')->format('Y-m-d');
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): ?self
    {
        return null === $row['training_from'] ? null : new self((string) $row['training_from'], (string) $row['checking_from'], (string) $row['checking_to']);
    }
}

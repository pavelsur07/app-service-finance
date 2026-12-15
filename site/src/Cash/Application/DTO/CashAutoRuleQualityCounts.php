<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

final readonly class CashAutoRuleQualityCounts
{
    public function __construct(
        public int $assigned = 0,
        public int $corrected = 0,
        public int $conflicts = 0,
        public int $confirmed = 0,
        public int $unknown = 0,
        public int $matched = 0,
    ) {
    }

    public function checked(): int
    {
        return $this->corrected + $this->confirmed;
    }

    public function verifiedAccuracy(): ?float
    {
        return 0 === $this->checked() ? null : 100.0 * $this->confirmed / $this->checked();
    }

    public function correctionRate(): ?float
    {
        return 0 === $this->assigned ? null : 100.0 * $this->corrected / $this->assigned;
    }
}

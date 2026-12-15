<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;

final readonly class CashAutoRuleCoverage
{
    public function __construct(
        public string $currency,
        public CashDirection $direction,
        public int $eligible,
        public int $covered,
        public int $unattributed,
        public int $observed,
        public int $noMatch,
        public int $categoryConflict,
        public string $eligibleAmount,
        public string $coveredAmount,
    ) {
    }

    public function directionLabel(): string
    {
        return CashTransactionAutoRuleOperationType::from($this->direction->value)->label();
    }

    public function countRate(): ?float
    {
        return 0 === $this->eligible ? null : 100.0 * $this->covered / $this->eligible;
    }

    public function amountRate(): ?string
    {
        return 0 === bccomp($this->eligibleAmount, '0', 2)
            ? null
            : bcdiv(bcmul($this->coveredAmount, '100', 2), $this->eligibleAmount, 2);
    }
}

<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

use App\Cash\Enum\Transaction\CashCategorySuggestionDecisionOutcome;

final readonly class CashAutoRuleSuggestionDecision
{
    public function __construct(
        public CashCategorySuggestionDecisionOutcome $outcome,
        public ?string $message = null,
        public bool $changed = false,
    ) {
    }
}

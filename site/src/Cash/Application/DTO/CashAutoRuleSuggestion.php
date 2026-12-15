<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;

final readonly class CashAutoRuleSuggestion
{
    public function __construct(
        public CashTransactionAutoRule $rule,
        public CashflowCategory $category,
        public string $token,
    ) {
    }
}

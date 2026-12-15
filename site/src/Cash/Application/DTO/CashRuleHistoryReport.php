<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

final readonly class CashRuleHistoryReport
{
    /** @param list<CashTransactionAutoRuleCandidate> $candidates */
    public function __construct(public array $candidates, public bool $limitExceeded = false, public bool $truncated = false)
    {
    }
}

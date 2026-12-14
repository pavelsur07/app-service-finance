<?php

declare(strict_types=1);

namespace App\Cash\Message;

final readonly class EnqueueCashAutoRuleRun
{
    public function __construct(
        public string $companyId,
        public string $runId,
    ) {
    }
}

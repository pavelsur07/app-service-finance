<?php

declare(strict_types=1);

namespace App\Cash\Message;

// Отдельный тип: воркер прежней версии не сможет применить его по правилам обычного фонового сообщения.
final readonly class ApplyCashAutoRuleRunItem
{
    public function __construct(
        public string $companyId,
        public string $runId,
        public string $transactionId,
    ) {
    }
}

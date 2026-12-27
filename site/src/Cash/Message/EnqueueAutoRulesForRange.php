<?php

declare(strict_types=1);

namespace App\Cash\Message;

use App\Cash\Enum\Transaction\CashTransactionAutoRuleApplyMode;

final readonly class EnqueueAutoRulesForRange
{
    /**
     * @param list<string>|null $moneyAccountIds
     */
    public function __construct(
        public string $companyId,
        public ?\DateTimeImmutable $from = null,
        public ?\DateTimeImmutable $to = null,
        public ?array $moneyAccountIds = null,
        public ?string $correlationId = null,
        public CashTransactionAutoRuleApplyMode $mode = CashTransactionAutoRuleApplyMode::SAFE,
        public ?string $initiatedByUserId = null,
        public ?string $producerTransactionId = null,
        public ?string $producerCashTransactionId = null,
        /** Когда возникло событие: задания по операциям наследуют это время. null — неизвестно, считается самым старым. */
        public ?\DateTimeImmutable $createdAt = null,
    ) {
    }

    public function __unserialize(array $data): void
    {
        $this->companyId = $data['companyId'];
        $this->from = $data['from'] ?? null;
        $this->to = $data['to'] ?? null;
        $this->moneyAccountIds = $data['moneyAccountIds'] ?? null;
        $this->correlationId = $data['correlationId'] ?? null;
        $this->mode = $data['mode'] ?? CashTransactionAutoRuleApplyMode::SAFE;
        $this->initiatedByUserId = $data['initiatedByUserId'] ?? null;
        $this->producerTransactionId = $data['producerTransactionId'] ?? null;
        $this->producerCashTransactionId = $data['producerCashTransactionId'] ?? null;
        $this->createdAt = $data['createdAt'] ?? null;
    }
}

<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

use App\Cash\Enum\Transaction\CashTransactionAutoRuleApplyMode;
use Ramsey\Uuid\Uuid;

final readonly class CashAutoRuleRunFilter
{
    /** @param list<string> $accountIds
     * @param list<string> $ruleIds
     */
    public function __construct(
        public \DateTimeImmutable $from,
        public \DateTimeImmutable $to,
        public CashTransactionAutoRuleApplyMode $mode,
        public array $accountIds = [],
        public array $ruleIds = [],
    ) {
        CashTransactionAutoRulePreviewFilter::fromStrings($from->format('Y-m-d'), $to->format('Y-m-d'), '50');
        foreach ([...$accountIds, ...$ruleIds] as $id) {
            if (!Uuid::isValid($id)) {
                throw new \InvalidArgumentException('Проверьте выбранные счета и правила.');
            }
        }
    }

    /** @return array{from: string, to: string, mode: string, accounts: list<string>, rules: list<string>} */
    public function toArray(): array
    {
        return [
            'from' => $this->from->format('Y-m-d'),
            'to' => $this->to->format('Y-m-d'),
            'mode' => $this->mode->value,
            'accounts' => $this->accountIds,
            'rules' => $this->ruleIds,
        ];
    }
}

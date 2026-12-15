<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField as Field;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionGroup as Group;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator as Operator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;

/** @phpstan-import-type CandidateCondition from CashTransactionAutoRuleCandidate */
final readonly class CashRulePhraseTarget
{
    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $companyParty = (string) $row['counterparty_id'];
        $direction = CashTransactionAutoRuleOperationType::from((string) $row['direction']);
        $category = (string) $row['category_id'];
        $phrase = $row['phrase'] ?? null;
        $status = $row['status'] ?? null;
        $exclusion = (bool) ($row['is_exclusion'] ?? false);
        $verified = isset($row['training_from']);
        $ruleId = $row['rule_id'] ?? null;
        $revision = isset($row['rule_revision']) ? (int) $row['rule_revision'] : null;

        return new self(
            $companyParty, (string) $row['counterparty_name'], $direction, $category, (string) $row['category_name'],
            $row['task_id'] ?? null, $status, $phrase, $exclusion,
            'ready' === $status && \is_string($phrase) ? CashTransactionAutoRuleCandidate::definitionKey(
                Field::COUNTERPARTY, $companyParty, $direction, $category, $verified ? null : $phrase,
                $verified ? self::ruleConditions($phrase, $exclusion) : [], $verified, $ruleId, $revision,
            ) : null,
            $ruleId, $revision, $row['rule_name'] ?? null,
        );
    }

    /** @return list<CandidateCondition> */
    public static function ruleConditions(string $phrase, bool $exclusion): array
    {
        return [[
            'field' => Field::DESCRIPTION, 'operator' => Operator::ANY_PHRASE, 'value' => $phrase,
            'group' => $exclusion ? Group::EXCLUSION : Group::REQUIRED,
        ]];
    }

    private function __construct(
        public string $counterpartyId,
        public string $counterpartyName,
        public CashTransactionAutoRuleOperationType $direction,
        public string $categoryId,
        public string $categoryName,
        public ?string $taskId,
        public ?string $status,
        public ?string $phrase,
        public bool $exclusion,
        public ?string $candidateKey,
        public ?string $ruleId,
        public ?int $ruleRevision,
        public ?string $ruleName,
    ) {
    }
}

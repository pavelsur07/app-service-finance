<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionGroup as Group;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator as Operator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;

/**
 * @phpstan-type CandidateCondition array{field: CashTransactionAutoRuleConditionField, operator: Operator, value: string, valueTo?: string, group?: Group}
 */
final readonly class CashTransactionAutoRuleCandidate
{
    /**
     * @param list<array{id: string, date: string}> $examples
     * @param list<CandidateCondition> $conditions
     */
    public function __construct(
        public CashTransactionAutoRuleConditionField $field,
        public string $value,
        public string $valueLabel,
        public CashTransactionAutoRuleOperationType $operationType,
        public string $categoryId,
        public string $categoryName,
        public int $sampleCount,
        public int $distinctDateCount,
        public array $examples = [],
        public ?string $phrase = null,
        public array $conditions = [],
        public ?CashRuleCandidateEvidence $evidence = null,
    ) {
    }

    public function key(): string
    {
        $definition = [$this->field, $this->value, $this->operationType, $this->categoryId];
        if (null !== $this->evidence) {
            $definition[] = 'verified';
        }
        if (null !== $this->phrase || [] !== $this->conditions) {
            $definition[] = [$this->phrase, $this->conditions];
        }

        return hash('sha256', json_encode($definition, \JSON_THROW_ON_ERROR));
    }

    public function fieldLabel(): string
    {
        return match ($this->field) {
            CashTransactionAutoRuleConditionField::COUNTERPARTY => 'Контрагент',
            CashTransactionAutoRuleConditionField::MONEY_ACCOUNT => 'Счёт',
            CashTransactionAutoRuleConditionField::MERCHANT_NAME => 'Продавец',
            CashTransactionAutoRuleConditionField::IMPORT_SOURCE => 'Источник импорта',
            CashTransactionAutoRuleConditionField::CURRENCY => 'Валюта',
            CashTransactionAutoRuleConditionField::DOCUMENT_TYPE => 'Тип документа',
            CashTransactionAutoRuleConditionField::IS_TRANSFER => 'Перевод между счетами',
            default => throw new \LogicException('Unsupported candidate condition field.'),
        };
    }

    public function operationTypeLabel(): string
    {
        return $this->operationType->label();
    }
}

<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\AutoRule;

use App\Cash\Application\DTO\CashTransactionAutoRuleMatchResult;
use App\Cash\Domain\Policy\CashAutoRuleComparisonRank;
use App\Cash\Domain\Policy\CashAutoRuleText;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleComparisonVersion;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionGroup;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleSkipReason;
use App\Company\Entity\Company;
use App\Util\StringNormalizer;

final readonly class CashAutoRuleMatcher
{
    public function __construct(private ?CashMerchantAliases $merchantAliases = null)
    {
    }

    /**
     * @param list<CashTransactionAutoRule> $rules
     * @param array<string, string>|null    $merchantCandidates Candidate IDs and labels for the transaction's observed spelling
     */
    public function match(CashTransaction $transaction, array $rules, ?array $merchantCandidates = null, bool $compareRanking = false): CashTransactionAutoRuleMatchResult
    {
        if (null !== $this->getSkipReason($transaction)) {
            return new CashTransactionAutoRuleMatchResult(null);
        }

        $texts = [];
        $matchingRules = [];
        foreach ($rules as $rule) {
            if ($this->ruleMatches($rule, $transaction, false, $merchantCandidates, $texts)) {
                $matchingRules[] = $rule;
            }
        }

        if ([] === $matchingRules) {
            return new CashTransactionAutoRuleMatchResult(null);
        }

        $rank = [];
        foreach ($matchingRules as $rule) {
            $rank[(string) $rule->getId()] = $compareRanking ? CashAutoRuleComparisonRank::forRule($rule) : [$rule->specificity()];
        }
        usort($matchingRules, static function (CashTransactionAutoRule $left, CashTransactionAutoRule $right) use ($rank): int {
            return $right->getPriority() <=> $left->getPriority()
                ?: $rank[(string) $right->getId()] <=> $rank[(string) $left->getId()]
                ?: strcmp((string) $left->getId(), (string) $right->getId());
        });

        $winners = [];
        $conflicts = [];
        foreach (['cashflowCategory', 'projectDirection', 'responsibilityCenterId', 'counterparty'] as $field) {
            $candidates = array_values(array_filter(
                $matchingRules,
                fn (CashTransactionAutoRule $rule): bool => null !== $rule->targetId($field),
            ));
            if ([] === $candidates) {
                continue;
            }

            $topRule = $candidates[0];
            $topRank = $rank[(string) $topRule->getId()];
            $contenders = array_values(array_filter(
                $candidates,
                static fn (CashTransactionAutoRule $rule): bool => $rule->getPriority() === $topRule->getPriority()
                    && $rank[(string) $rule->getId()] === $topRank,
            ));
            $targetIds = array_unique(array_map(
                fn (CashTransactionAutoRule $rule): ?string => $rule->targetId($field),
                $contenders,
            ));

            if (count($targetIds) > 1) {
                $conflicts[$field] = $contenders;
            } else {
                $winners[$field] = $topRule;
            }
        }

        $conflictingRules = [];
        foreach ($conflicts as $fieldConflicts) {
            foreach ($fieldConflicts as $conflictingRule) {
                $conflictingRules[(string) $conflictingRule->getId()] = $conflictingRule;
            }
        }

        return new CashTransactionAutoRuleMatchResult(
            $winners['cashflowCategory']
                ?? $winners['projectDirection']
                ?? $winners['responsibilityCenterId']
                ?? $winners['counterparty']
                ?? null,
            array_values($conflictingRules),
            $matchingRules,
            $winners,
            $conflicts,
            array_any($matchingRules, static fn (CashTransactionAutoRule $rule): bool => $rule->hasCardSignals())
                ? $this->resolveMerchantCounterparty($transaction, $merchantCandidates)
                : null,
        );
    }

    /** @param array<string, string>|null $merchantCandidates */
    public function matches(
        CashTransactionAutoRule $rule,
        CashTransaction $transaction,
        bool $ignorePurposeExclusions = false,
        ?array $merchantCandidates = null,
    ): bool {
        $texts = [];

        return $this->ruleMatches($rule, $transaction, $ignorePurposeExclusions, $merchantCandidates, $texts);
    }

    /**
     * @param array<string, string>|null $merchantCandidates
     * @param array<string, string>      $texts
     */
    private function ruleMatches(
        CashTransactionAutoRule $rule,
        CashTransaction $transaction,
        bool $ignorePurposeExclusions,
        ?array $merchantCandidates,
        array &$texts,
    ): bool {
        if (!$this->belongsToSameCompany($rule->getCompany(), $transaction->getCompany())
            || !$this->hasConsistentCompanyScope($rule)) {
            return false;
        }

        $operationType = $rule->getOperationType();
        if (CashTransactionAutoRuleOperationType::ANY === $operationType && $rule->hasCardSignals()) {
            return false;
        }
        if ('INFLOW' === $operationType->value && CashDirection::INFLOW !== $transaction->getDirection()) {
            return false;
        }
        if ('OUTFLOW' === $operationType->value && CashDirection::OUTFLOW !== $transaction->getDirection()) {
            return false;
        }

        $hasAlternative = false;
        $matchedAlternative = false;
        foreach ($rule->getConditions() as $condition) {
            $group = $condition->getGroup();
            if (CashTransactionAutoRuleConditionGroup::EXCLUSION === $group && $ignorePurposeExclusions) {
                continue;
            }
            $matches = $this->conditionMatches(
                $condition,
                $transaction,
                CashTransactionAutoRuleComparisonVersion::NORMALIZED === $rule->getComparisonVersion(),
                $ignorePurposeExclusions,
                $merchantCandidates,
                $texts,
            );
            if (CashTransactionAutoRuleConditionGroup::ALTERNATIVE === $group) {
                $hasAlternative = true;
                $matchedAlternative = $matchedAlternative || $matches;
            } elseif ($matches !== (CashTransactionAutoRuleConditionGroup::REQUIRED === $group)) {
                return false;
            }
        }

        return !$hasAlternative || $matchedAlternative;
    }

    /**
     * @param array<string, string>|null $merchantCandidates
     * @param array<string, string>      $texts
     */
    private function conditionMatches(
        CashTransactionAutoRuleCondition $condition,
        CashTransaction $transaction,
        bool $normalized,
        bool $ignorePurposeExclusions,
        ?array $merchantCandidates,
        array &$texts,
    ): bool {
        if ($condition->isCardSignal()) {
            return $normalized && $this->cardConditionMatches($condition, $transaction, $ignorePurposeExclusions, $merchantCandidates, $texts);
        }
        if ($normalized && $condition->getField()->isText()) {
            $field = $condition->getField();
            $text = $texts[$field->value] ??= CashAutoRuleText::normalize(
                CashTransactionAutoRuleConditionField::DESCRIPTION === $field
                    ? $transaction->getDescription()
                    : $transaction->getCounterparty()?->getName(),
            );

            return CashAutoRuleText::matchesNormalizedText($text, $condition->getOperator(), $condition->getValue(), $ignorePurposeExclusions);
        }

        $operator = $condition->getOperator();
        $value = (string) ($condition->getValue() ?? '');
        $valueTo = (string) ($condition->getValueTo() ?? '');
        $exactValue = trim($value);

        return match ($condition->getField()) {
            CashTransactionAutoRuleConditionField::COUNTERPARTY => null !== $condition->getCounterparty()
                && $transaction->getCounterparty()?->getId() === $condition->getCounterparty()->getId(),
            CashTransactionAutoRuleConditionField::COUNTERPARTY_NAME => StringNormalizer::contains(
                $transaction->getCounterparty()?->getName() ?? '',
                $value,
            ),
            CashTransactionAutoRuleConditionField::INN => preg_replace('/\D+/', '', (string) ($transaction->getCounterparty()?->getInn() ?? ''))
                === preg_replace('/\D+/', '', $value),
            CashTransactionAutoRuleConditionField::DATE => $this->dateMatches(
                $transaction->getOccurredAt(),
                $operator,
                $value,
                $valueTo,
            ),
            CashTransactionAutoRuleConditionField::AMOUNT => $this->amountMatches(
                $transaction->getAmount(),
                $operator,
                $value,
                $valueTo,
            ),
            CashTransactionAutoRuleConditionField::DESCRIPTION => $this->purposeMatches(
                $texts['legacyDescription'] ??= StringNormalizer::normalize((string) $transaction->getDescription()),
                $value,
                $operator,
                $ignorePurposeExclusions,
            ),
            CashTransactionAutoRuleConditionField::CURRENCY => $transaction->getCurrency() === $exactValue,
            CashTransactionAutoRuleConditionField::IMPORT_SOURCE => CashTransactionAutoRuleCondition::MISSING_IMPORT_SOURCE_VALUE === $exactValue
                ? null === $transaction->getImportSource()
                : $transaction->getImportSource() === $exactValue,
            CashTransactionAutoRuleConditionField::IS_TRANSFER => $transaction->isTransfer() === ('true' === $exactValue),
            CashTransactionAutoRuleConditionField::DOCUMENT_TYPE => $this->normalizedExactText($transaction->getDocType())
                === $this->normalizedExactText($value),
            CashTransactionAutoRuleConditionField::MONEY_ACCOUNT => $transaction->getMoneyAccount()->getId()
                === $condition->getMoneyAccount()?->getId(),
            default => false,
        };
    }

    /**
     * @param array<string, string>|null $merchantCandidates
     * @param array<string, string>      $texts
     */
    private function cardConditionMatches(
        CashTransactionAutoRuleCondition $condition,
        CashTransaction $transaction,
        bool $ignoreExclusions,
        ?array $merchantCandidates,
        array &$texts,
    ): bool {
        $card = $transaction->getCardPayment();
        if (null === $card || $transaction->isTransfer()
            || ('REFUND' === $card['kind']) !== (CashDirection::INFLOW === $transaction->getDirection())) {
            return false;
        }

        $value = trim((string) $condition->getValue());

        return match ($condition->getField()) {
            CashTransactionAutoRuleConditionField::MERCHANT_NAME => CashAutoRuleText::matchesNormalizedText(
                $texts[CashTransactionAutoRuleConditionField::MERCHANT_NAME->value] ??= CashAutoRuleText::normalize($card['merchant']),
                $condition->getOperator(), $condition->getValue(), $ignoreExclusions,
            ),
            CashTransactionAutoRuleConditionField::MERCHANT_COUNTERPARTY => null !== $condition->getCounterparty()
                && $condition->getCounterparty()->getId() === $this->resolveMerchantCounterparty($transaction, $merchantCandidates),
            CashTransactionAutoRuleConditionField::MERCHANT_MCC => $card['mcc'] === $value,
            CashTransactionAutoRuleConditionField::MERCHANT_TERMINAL => $card['terminalId'] === $value,
            CashTransactionAutoRuleConditionField::CARD_OPERATION => $card['kind'] === $value,
            default => false,
        };
    }

    /**
     * @return array{merchant: ?string, mcc: ?string, terminal_id: ?string, kind: string, recognition: string, counterparty_id: ?string, counterparty_label: ?string, candidates: int}|null
     */
    public function merchantEvidence(CashTransaction $transaction): ?array
    {
        $card = $transaction->getCardPayment();
        if (null === $card) {
            return null;
        }

        $counterparty = $transaction->getCounterparty();
        $candidates = null === $counterparty ? $this->merchantCandidates($transaction, $card['merchant']) : [];
        $id = $this->resolveMerchantCounterparty($transaction, $candidates);
        $label = $counterparty?->getDisplayName();
        if (null === $label || '' === $label) {
            $label = $counterparty?->getName();
        }

        return [
            'merchant' => $card['merchant'],
            'mcc' => $card['mcc'],
            'terminal_id' => $card['terminalId'],
            'kind' => $card['kind'],
            'recognition' => match (true) {
                null !== $id && null !== $counterparty => 'explicit',
                null !== $id => 'linked',
                count($candidates) > 1 => 'ambiguous',
                default => 'unresolved',
            },
            'counterparty_id' => $id,
            'counterparty_label' => null === $id ? null : ($label ?? $candidates[$id]),
            'candidates' => count($candidates),
        ];
    }

    /** @return array<string, string> */
    private function merchantCandidates(CashTransaction $transaction, ?string $merchant): array
    {
        return null === $merchant
            ? []
            : $this->merchantAliases?->candidates((string) $transaction->getCompany()->getId(), $merchant) ?? [];
    }

    /** @param array<string, string>|null $candidates */
    private function resolveMerchantCounterparty(CashTransaction $transaction, ?array $candidates): ?string
    {
        $card = $transaction->getCardPayment();
        if (null === $card) {
            return null;
        }
        $counterparty = $transaction->getCounterparty();
        if (null !== $counterparty) {
            return $this->belongsToSameCompany($transaction->getCompany(), $counterparty->getCompany()) ? $counterparty->getId() : null;
        }
        $candidates ??= $this->merchantCandidates($transaction, $card['merchant']);

        return 1 === count($candidates) ? array_key_first($candidates) : null;
    }

    private function purposeMatches(
        string $normalizedDescription,
        string $value,
        CashTransactionAutoRuleConditionOperator $operator,
        bool $ignoreExclusions,
    ): bool {
        if ('' === trim($normalizedDescription) || '' === trim($value)) {
            return false;
        }

        return match ($operator) {
            CashTransactionAutoRuleConditionOperator::CONTAINS => false !== mb_strpos($normalizedDescription, StringNormalizer::normalize($value)),
            CashTransactionAutoRuleConditionOperator::NOT_CONTAINS => $ignoreExclusions || false === mb_strpos($normalizedDescription, StringNormalizer::normalize($value)),
            CashTransactionAutoRuleConditionOperator::EQUAL => trim($normalizedDescription) === StringNormalizer::normalize(trim($value)),
            default => false,
        };
    }

    private function normalizedExactText(?string $value): string
    {
        return mb_strtolower(trim((string) $value), 'UTF-8');
    }

    private function dateMatches(
        \DateTimeImmutable $date,
        CashTransactionAutoRuleConditionOperator $operator,
        string $value,
        string $valueTo,
    ): bool {
        $from = new \DateTimeImmutable($value.' 00:00:00');
        $to = new \DateTimeImmutable(
            (CashTransactionAutoRuleConditionOperator::BETWEEN === $operator ? $valueTo : $value).' 23:59:59',
        );

        return $date >= $from && $date <= $to;
    }

    private function amountMatches(
        string $amount,
        CashTransactionAutoRuleConditionOperator $operator,
        string $value,
        string $valueTo,
    ): bool {
        $value = CashTransactionAutoRuleCondition::normalizeAmount($value);
        $valueTo = CashTransactionAutoRuleCondition::normalizeAmount($valueTo);
        if (null === $value) {
            return false;
        }

        $comparedToValue = \bccomp($amount, $value, 2);

        return match ($operator) {
            CashTransactionAutoRuleConditionOperator::BETWEEN => $comparedToValue >= 0
                && null !== $valueTo && \bccomp($amount, $valueTo, 2) <= 0,
            CashTransactionAutoRuleConditionOperator::GREATER_THAN => $comparedToValue > 0,
            CashTransactionAutoRuleConditionOperator::LESS_THAN => $comparedToValue < 0,
            default => 0 === $comparedToValue,
        };
    }

    private function hasConsistentCompanyScope(CashTransactionAutoRule $rule): bool
    {
        $company = $rule->getCompany();

        if (null !== $rule->getCashflowCategory()
            && !$this->belongsToSameCompany($company, $rule->getCashflowCategory()->getCompany())) {
            return false;
        }

        if (null !== $rule->getProjectDirection()
            && !$this->belongsToSameCompany($company, $rule->getProjectDirection()->getCompany())) {
            return false;
        }

        if (null !== $rule->getCounterparty()
            && !$this->belongsToSameCompany($company, $rule->getCounterparty()->getCompany())) {
            return false;
        }

        foreach ($rule->getConditions() as $condition) {
            if (null !== $condition->getCounterparty()
                && !$this->belongsToSameCompany($company, $condition->getCounterparty()->getCompany())) {
                return false;
            }
            if (null !== $condition->getMoneyAccount()
                && !$this->belongsToSameCompany($company, $condition->getMoneyAccount()->getCompany())) {
                return false;
            }
        }

        return true;
    }

    private function belongsToSameCompany(Company $left, Company $right): bool
    {
        return null !== $left->getId() && $left->getId() === $right->getId();
    }

    public function getSkipReason(CashTransaction $transaction): ?CashTransactionAutoRuleSkipReason
    {
        if ($transaction->isDeleted()) {
            return CashTransactionAutoRuleSkipReason::DELETED;
        }

        $lockBefore = $transaction->getCompany()->getFinanceLockBefore();
        if (null !== $lockBefore && $transaction->getOccurredAt()->setTime(0, 0) < $lockBefore->setTime(0, 0)) {
            return CashTransactionAutoRuleSkipReason::LOCKED_PERIOD;
        }

        // Ручная разбивка по статьям — осознанное решение человека, и правило не вправе
        // его переписать. Проверка стоит здесь, а не в синхронизаторе строк: там ранний
        // выход оставил бы колонку и строки рассинхронизированными, потому что колонку
        // правило успело бы поменять до него.
        if ($transaction->getSplits()->count() > 1) {
            return CashTransactionAutoRuleSkipReason::MANUAL_SPLIT;
        }

        return null;
    }
}

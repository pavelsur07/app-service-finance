<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Application\DTO\CashAutoRuleSuggestion;
use App\Cash\Application\DTO\CashCategorySuggestionView;
use App\Cash\Application\DTO\CashTransactionAutoRuleApplicationPlan;
use App\Cash\Application\DTO\CashTransactionAutoRuleMatchResult;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleSkipReason;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/**
 * Окно «Автоправило» для одной операции (остров «Операции ДДС»): что найдено, что изменится,
 * что пропущено из-за конфликтов.
 */
#[OA\Schema(
    schema: 'CashAutoRulePreviewResponse',
    required: ['status', 'message', 'rule', 'conflicts', 'pair_issue', 'changes', 'conflicting_rules', 'matching_rules', 'confirmation', 'assignment', 'fields', 'suggestions', 'ai_suggestion'],
    properties: [
        new OA\Property(property: 'suggestions', type: 'array', items: new OA\Items(
            required: ['rule_id', 'rule_name', 'revision', 'category_id', 'category_name', 'confirmation'],
            properties: [
                new OA\Property(property: 'rule_id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'rule_name', type: 'string'),
                new OA\Property(property: 'revision', type: 'integer'),
                new OA\Property(property: 'category_id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'category_name', type: 'string'),
                new OA\Property(property: 'confirmation', type: 'string', nullable: true),
            ],
            type: 'object',
        )),
        new OA\Property(property: 'ai_suggestion', required: ['id', 'category_name'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'category_name', type: 'string'),
        ], type: 'object', nullable: true),
        new OA\Property(property: 'status', type: 'string', enum: ['skipped', 'found', 'conflict', 'none']),
        new OA\Property(property: 'message', description: 'Причина пропуска операции (skipped) или статьи ДДС (found)', type: 'string', nullable: true),
        new OA\Property(property: 'rule', required: ['id', 'name', 'operation_type'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'operation_type', type: 'string'),
        ], type: 'object', nullable: true),
        new OA\Property(property: 'conflicts', description: 'Поля, которые будут пропущены', type: 'array', items: new OA\Items(required: ['field', 'rules'], properties: [
            new OA\Property(property: 'field', type: 'string'),
            new OA\Property(property: 'rules', type: 'array', items: new OA\Items(type: 'string')),
        ], type: 'object')),
        new OA\Property(property: 'pair_issue', required: ['title', 'label'], properties: [
            new OA\Property(property: 'title', type: 'string'),
            new OA\Property(property: 'label', type: 'string'),
        ], type: 'object', nullable: true),
        new OA\Property(property: 'changes', type: 'array', items: new OA\Items(required: ['field', 'label', 'from', 'to', 'from_id', 'to_id', 'rule_id', 'revision'], properties: [
            new OA\Property(property: 'field', type: 'string'),
            new OA\Property(property: 'from_id', type: 'string', nullable: true),
            new OA\Property(property: 'to_id', type: 'string', nullable: true),
            new OA\Property(property: 'rule_id', type: 'string', format: 'uuid', nullable: true),
            new OA\Property(property: 'revision', type: 'integer'),
            new OA\Property(property: 'label', type: 'string'),
            new OA\Property(property: 'from', type: 'string'),
            new OA\Property(property: 'to', type: 'string'),
        ], type: 'object')),
        new OA\Property(property: 'fields', type: 'array', items: new OA\Items(required: ['field', 'label', 'status', 'reason', 'rule_id', 'other_rule_ids', 'conflicting_rule_ids', 'from', 'from_id'], properties: [
            new OA\Property(property: 'field', type: 'string'),
            new OA\Property(property: 'label', type: 'string'),
            new OA\Property(property: 'status', type: 'string', enum: ['change', 'unchanged', 'skipped', 'conflict']),
            new OA\Property(property: 'reason', type: 'string', nullable: true),
            new OA\Property(property: 'rule_id', type: 'string', nullable: true),
            new OA\Property(property: 'from', type: 'string'),
            new OA\Property(property: 'from_id', type: 'string', nullable: true),
            new OA\Property(property: 'other_rule_ids', type: 'array', items: new OA\Items(type: 'string')),
            new OA\Property(property: 'conflicting_rule_ids', type: 'array', items: new OA\Items(type: 'string')),
        ], type: 'object')),
        new OA\Property(property: 'assignment', required: ['source', 'actor_id', 'actor_label', 'assigned_at', 'rule_id', 'revision', 'definition'], properties: [
            new OA\Property(property: 'source', type: 'string', enum: ['rule', 'ai', 'manual']),
            new OA\Property(property: 'actor_id', type: 'string', format: 'uuid', nullable: true),
            new OA\Property(property: 'actor_label', type: 'string', nullable: true),
            new OA\Property(property: 'assigned_at', type: 'string', format: 'date-time'),
            new OA\Property(property: 'rule_id', type: 'string', format: 'uuid', nullable: true),
            new OA\Property(property: 'revision', type: 'integer', nullable: true),
            new OA\Property(property: 'definition', allOf: [new OA\Schema(ref: new Model(type: CashAutoRuleExplanation::class))], nullable: true),
        ], type: 'object', nullable: true),
        new OA\Property(property: 'card_payment', required: ['merchant', 'mcc', 'terminal_id', 'kind', 'recognition', 'counterparty_id', 'counterparty_label', 'candidates'], properties: [
            new OA\Property(property: 'merchant', type: 'string', nullable: true),
            new OA\Property(property: 'mcc', type: 'string', nullable: true),
            new OA\Property(property: 'terminal_id', type: 'string', nullable: true),
            new OA\Property(property: 'kind', type: 'string', enum: ['PURCHASE', 'REFUND']),
            new OA\Property(property: 'recognition', type: 'string', enum: ['explicit', 'linked', 'ambiguous', 'unresolved']),
            new OA\Property(property: 'counterparty_id', type: 'string', format: 'uuid', nullable: true),
            new OA\Property(property: 'counterparty_label', type: 'string', nullable: true),
            new OA\Property(property: 'candidates', type: 'integer'),
        ], type: 'object'),
        new OA\Property(property: 'confirmation', type: 'string', nullable: true),
        new OA\Property(property: 'matching_rules', type: 'array', items: new OA\Items(ref: new Model(type: CashAutoRuleExplanation::class))),
        new OA\Property(property: 'conflicting_rules', type: 'array', items: new OA\Items(required: ['name', 'priority'], properties: [
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'priority', type: 'integer'),
        ], type: 'object')),
    ],
)]
final readonly class CashAutoRulePreviewResponse
{
    private const FIELD_LABELS = [
        'cashflowCategory' => 'Статья ДДС',
        'projectDirection' => 'Проект',
        'responsibilityCenterId' => 'ЦФО',
        'counterparty' => 'Контрагент',
    ];

    /**
     * @param array<string, mixed> $body
     */
    private function __construct(private array $body)
    {
    }

    /**
     * @param array<string, mixed>|null $assignment
     * @param array<string, mixed> $preview результат `CashTransactionAutoRuleService::previewTransaction()`
     * @param list<CashAutoRuleSuggestion> $suggestions
     */
    public static function fromPreview(
        array $preview,
        ?string $confirmation = null,
        ?array $assignment = null,
        array $suggestions = [],
        bool $canDecide = false,
        ?CashCategorySuggestionView $aiSuggestion = null,
    ): self {
        $transaction = $preview['transaction'] ?? null;
        if (!$transaction instanceof CashTransaction) {
            throw new \LogicException('Предпросмотр автоправила без операции.');
        }
        $rule = ($preview['rule'] ?? null) instanceof CashTransactionAutoRule ? $preview['rule'] : null;
        $plan = ($preview['plan'] ?? null) instanceof CashTransactionAutoRuleApplicationPlan ? $preview['plan'] : null;
        $skipReason = ($preview['skipReason'] ?? null) instanceof CashTransactionAutoRuleSkipReason ? $preview['skipReason'] : null;
        $centers = array_filter((array) ($preview['responsibilityCenterLabels'] ?? []), 'is_string');
        $conflictingRules = array_values(array_filter((array) ($preview['conflictingRules'] ?? []), static fn (mixed $r): bool => $r instanceof CashTransactionAutoRule));

        $changes = [];
        if (null !== $plan) {
            foreach ($plan->changes as $field => $change) {
                $winner = $plan->rulesByField[$field] ?? $plan->rule;
                [$from, $to] = match ($field) {
                    'cashflowCategory' => [$transaction->getCashflowCategory()?->getName(), $plan->cashflowCategory?->getName()],
                    'projectDirection' => [$transaction->getProjectDirection()?->getName(), $plan->projectDirection?->getName()],
                    'responsibilityCenterId' => [$centers[$change['before'] ?? ''] ?? $change['before'], $centers[$change['after'] ?? ''] ?? $change['after']],
                    'counterparty' => [$transaction->getCounterparty()?->getName(), $plan->counterparty?->getName()],
                    default => [$change['before'], $change['after']],
                };
                $changes[] = [
                    'field' => $field,
                    'label' => self::FIELD_LABELS[$field] ?? $field,
                    'from' => $from ?? 'Не задано',
                    'to' => $to ?? 'Не задано',
                    'from_id' => $change['before'],
                    'to_id' => $change['after'],
                    'rule_id' => $winner->getId(),
                    'revision' => $winner->getRevision(),
                ];
            }
        }
        $match = ($preview['match'] ?? null) instanceof CashTransactionAutoRuleMatchResult ? $preview['match'] : null;
        $conflicts = [];
        foreach ((array) ($preview['conflicts'] ?? []) as $field => $rules) {
            $names = [];
            foreach ((array) $rules as $conflictingRule) {
                if ($conflictingRule instanceof CashTransactionAutoRule) {
                    $names[] = $conflictingRule->getName();
                }
            }
            $conflicts[] = ['field' => self::FIELD_LABELS[$field] ?? (string) $field, 'rules' => $names];
        }

        $status = match (true) {
            null !== $skipReason => 'skipped',
            null !== $rule => 'found',
            [] !== $conflictingRules => 'conflict',
            default => 'none',
        };

        return new self([
            'ai_suggestion' => null === $aiSuggestion ? null : ['id' => $aiSuggestion->id, 'category_name' => $aiSuggestion->categoryName],
            'suggestions' => array_map(static fn (CashAutoRuleSuggestion $suggestion): array => [
                'rule_id' => $suggestion->rule->getId(),
                'rule_name' => $suggestion->rule->getName(),
                'revision' => $suggestion->rule->getRevision(),
                'category_id' => $suggestion->category->getId(),
                'category_name' => $suggestion->category->getName(),
                'confirmation' => $canDecide ? $suggestion->token : null,
            ], $suggestions),
            'status' => $status,
            'confirmation' => $confirmation,
            'assignment' => $assignment,
            ...isset($preview['cardPayment']) ? ['card_payment' => $preview['cardPayment']] : [],
            'fields' => null === $match ? [] : self::fieldResults($transaction, $match, $plan, $centers),
            'matching_rules' => array_map(static fn (CashTransactionAutoRule $rule): array => $rule->explanation(), $match->matchingRules ?? []),
            'message' => $skipReason?->label() ?? $plan?->categoryIssue,
            'rule' => null === $rule ? null : ['id' => (string) $rule->getId(), 'name' => $rule->getName(), 'operation_type' => $rule->getOperationType()->value],
            'conflicts' => 'found' === $status ? $conflicts : [],
            'pair_issue' => null === $plan?->pairIssue ? null : ['title' => $plan->pairIssue->value, 'label' => $plan->pairIssue->label()],
            'changes' => 'found' === $status ? $changes : [],
            'conflicting_rules' => 'conflict' === $status
                ? array_map(static fn (CashTransactionAutoRule $r): array => ['name' => $r->getName(), 'priority' => $r->getPriority()], $conflictingRules)
                : [],
        ]);
    }

    /**
     * @param array<string, string> $centers
     *
     * @return list<array<string, mixed>>
     */
    private static function fieldResults(CashTransaction $transaction, CashTransactionAutoRuleMatchResult $match, ?CashTransactionAutoRuleApplicationPlan $plan, array $centers): array
    {
        $fields = [];
        foreach (self::FIELD_LABELS as $field => $label) {
            $winner = $match->winners[$field] ?? null;
            $conflicts = $match->conflicts[$field] ?? [];
            $other = [];
            foreach ($match->matchingRules as $candidate) {
                if (null !== $candidate->targetId($field) && $winner !== $candidate && !in_array($candidate, $conflicts, true)) {
                    $other[] = $candidate->getId();
                }
            }
            if (null === $winner && [] === $conflicts) {
                continue;
            }

            $centerId = $transaction->getResponsibilityCenterId();
            [$fromId, $from] = match ($field) {
                'cashflowCategory' => [$transaction->getCashflowCategory()?->getId(), $transaction->getCashflowCategory()?->getName()],
                'projectDirection' => [$transaction->getProjectDirection()?->getId(), $transaction->getProjectDirection()?->getName()],
                'responsibilityCenterId' => [$centerId, $centers[$centerId ?? ''] ?? $centerId],
                'counterparty' => [$transaction->getCounterparty()?->getId(), $transaction->getCounterparty()?->getName()],
            };
            $changed = isset($plan->changes[$field]);
            $issue = match ($field) {
                'cashflowCategory' => $plan?->categoryIssue,
                'projectDirection', 'responsibilityCenterId' => $plan?->pairIssue?->label(),
                default => null,
            };
            $fields[] = [
                'field' => $field,
                'label' => $label,
                'status' => match (true) {
                    [] !== $conflicts => 'conflict',
                    $changed => 'change',
                    null !== $issue => 'skipped',
                    default => 'unchanged',
                },
                'from' => $from ?? 'Не задано',
                'from_id' => $fromId,
                'reason' => match (true) {
                    [] !== $conflicts => 'Совпали правила с одинаковым рангом и разными целями.',
                    $changed => null,
                    default => $issue ?? 'Текущее значение сохраняется в безопасном режиме.',
                },
                'rule_id' => $winner?->getId(),
                'other_rule_ids' => $other,
                'conflicting_rule_ids' => array_map(static fn (CashTransactionAutoRule $rule): ?string => $rule->getId(), $conflicts),
            ];
        }

        return $fields;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->body;
    }
}

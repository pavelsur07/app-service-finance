<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Application\DTO\CashTransactionAutoRuleApplicationPlan;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleSkipReason;
use OpenApi\Attributes as OA;

/**
 * Окно «Автоправило» для одной операции (остров «Операции ДДС»): что найдено, что изменится,
 * что пропущено из-за конфликтов; показываются только смены проекта и ЦФО.
 */
#[OA\Schema(
    schema: 'CashAutoRulePreviewResponse',
    required: ['status', 'message', 'rule', 'conflicts', 'pair_issue', 'changes', 'conflicting_rules'],
    properties: [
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
        new OA\Property(property: 'changes', type: 'array', items: new OA\Items(required: ['label', 'from', 'to'], properties: [
            new OA\Property(property: 'label', type: 'string'),
            new OA\Property(property: 'from', type: 'string'),
            new OA\Property(property: 'to', type: 'string'),
        ], type: 'object')),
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
     * @param array<string, mixed> $preview результат `CashTransactionAutoRuleService::previewTransaction()`
     */
    public static function fromPreview(array $preview): self
    {
        $transaction = $preview['transaction'] ?? null;
        if (!$transaction instanceof CashTransaction) {
            throw new \LogicException('Предпросмотр автоправила без операции.');
        }
        $rule = ($preview['rule'] ?? null) instanceof CashTransactionAutoRule ? $preview['rule'] : null;
        $plan = ($preview['plan'] ?? null) instanceof CashTransactionAutoRuleApplicationPlan ? $preview['plan'] : null;
        $skipReason = ($preview['skipReason'] ?? null) instanceof CashTransactionAutoRuleSkipReason ? $preview['skipReason'] : null;
        $centers = array_filter((array) ($preview['responsibilityCenterLabels'] ?? []), 'is_string');
        $conflictingRules = array_values(array_filter((array) ($preview['conflictingRules'] ?? []), static fn (mixed $r): bool => $r instanceof CashTransactionAutoRule));

        // Окно показывает только смену проекта и ЦФО — как прежний фрагмент.
        $changes = [];
        foreach (null === $plan ? [] : array_keys($plan->changes) as $field) {
            if ('projectDirection' === $field) {
                $changes[] = ['label' => 'Проект', 'from' => $transaction->getProjectDirection()?->getName() ?? 'Не задано', 'to' => $plan?->projectDirection?->getName() ?? 'Не задано'];
            } elseif ('responsibilityCenterId' === $field) {
                $from = $transaction->getResponsibilityCenterId();
                $to = $plan?->responsibilityCenterId;
                $changes[] = ['label' => 'ЦФО', 'from' => null === $from ? 'Не задано' : ($centers[$from] ?? $from), 'to' => null === $to ? 'Не задано' : ($centers[$to] ?? $to)];
            }
        }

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
            'status' => $status,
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
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->body;
    }
}

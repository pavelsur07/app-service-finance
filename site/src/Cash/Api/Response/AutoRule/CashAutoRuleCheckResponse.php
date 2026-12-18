<?php

declare(strict_types=1);

namespace App\Cash\Api\Response\AutoRule;

use App\Cash\Application\DTO\CashAutoRulePreviewImpact;
use App\Cash\Application\DTO\CashTransactionAutoRuleApplicationPlan;
use App\Cash\Application\DTO\CashTransactionAutoRuleMatchResult;
use App\Cash\Application\DTO\CashTransactionAutoRulePreviewFilter;
use App\Cash\Application\DTO\CashTransactionAutoRulePreviewResult;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleMode;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleSkipReason;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/**
 * Проверка сохранённого правила на операциях периода: сводка, разбивки, блоки предпросмотра
 * и строки с готовыми текстами плана и статуса. Ничего не меняет.
 */
#[OA\Schema(
    schema: 'CashAutoRuleCheckResponse',
    required: ['rule', 'filter', 'alerts', 'summary', 'changes_by_field', 'breakdowns', 'all_rub', 'preview', 'rows'],
    properties: [
        new OA\Property(property: 'rule', required: ['id', 'name', 'priority', 'mode', 'mode_label'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'priority', type: 'integer'),
            new OA\Property(property: 'mode', type: 'string', enum: ['disabled', 'suggest', 'automatic']),
            new OA\Property(property: 'mode_label', type: 'string'),
        ], type: 'object'),
        new OA\Property(property: 'filter', description: 'Применённые период и лимит (лимит зажат в 10…200)', required: ['date_from', 'date_to', 'limit'], properties: [
            new OA\Property(property: 'date_from', type: 'string', format: 'date'),
            new OA\Property(property: 'date_to', type: 'string', format: 'date'),
            new OA\Property(property: 'limit', type: 'integer'),
        ], type: 'object'),
        new OA\Property(property: 'alerts', type: 'array', items: new OA\Items(required: ['level', 'message'], properties: [
            new OA\Property(property: 'level', type: 'string', enum: ['warning', 'info']),
            new OA\Property(property: 'message', type: 'string'),
        ], type: 'object')),
        new OA\Property(property: 'summary', required: ['scanned', 'matched', 'would_change', 'no_change', 'skipped', 'conflicts'], properties: [
            new OA\Property(property: 'scanned', description: 'Проверено', type: 'integer'),
            new OA\Property(property: 'matched', description: 'Совпало с правилом', type: 'integer'),
            new OA\Property(property: 'would_change', description: 'Будут изменения', type: 'integer'),
            new OA\Property(property: 'no_change', description: 'Без изменений', type: 'integer'),
            new OA\Property(property: 'skipped', description: 'Пропущено', type: 'integer'),
            new OA\Property(property: 'conflicts', description: 'С конфликтами', type: 'integer'),
        ], type: 'object'),
        new OA\Property(property: 'changes_by_field', description: 'Изменения по полям', type: 'array', items: new OA\Items(required: ['field', 'label', 'count'], properties: [
            new OA\Property(property: 'field', type: 'string', enum: ['cashflowCategory', 'projectDirection', 'responsibilityCenterId', 'counterparty']),
            new OA\Property(property: 'label', type: 'string'),
            new OA\Property(property: 'count', type: 'integer'),
        ], type: 'object')),
        new OA\Property(property: 'breakdowns', description: 'По месяцам, валютам, итоговой статье, проекту, ЦФО', required: ['by_month', 'by_currency', 'by_category', 'by_project', 'by_responsibility_center'], properties: [
            new OA\Property(property: 'by_month', type: 'array', items: new OA\Items(required: ['key', 'label', 'matched', 'would_change', 'conflicts', 'skipped'], properties: [new OA\Property(property: 'key', type: 'string'), new OA\Property(property: 'label', type: 'string'), new OA\Property(property: 'matched', type: 'integer'), new OA\Property(property: 'would_change', type: 'integer'), new OA\Property(property: 'conflicts', type: 'integer'), new OA\Property(property: 'skipped', type: 'integer')], type: 'object')),
            new OA\Property(property: 'by_currency', type: 'array', items: new OA\Items(required: ['key', 'label', 'matched', 'would_change', 'conflicts', 'skipped'], properties: [new OA\Property(property: 'key', type: 'string'), new OA\Property(property: 'label', type: 'string'), new OA\Property(property: 'matched', type: 'integer'), new OA\Property(property: 'would_change', type: 'integer'), new OA\Property(property: 'conflicts', type: 'integer'), new OA\Property(property: 'skipped', type: 'integer')], type: 'object')),
            new OA\Property(property: 'by_category', type: 'array', items: new OA\Items(required: ['key', 'label', 'matched', 'would_change', 'conflicts', 'skipped'], properties: [new OA\Property(property: 'key', type: 'string'), new OA\Property(property: 'label', type: 'string'), new OA\Property(property: 'matched', type: 'integer'), new OA\Property(property: 'would_change', type: 'integer'), new OA\Property(property: 'conflicts', type: 'integer'), new OA\Property(property: 'skipped', type: 'integer')], type: 'object')),
            new OA\Property(property: 'by_project', type: 'array', items: new OA\Items(required: ['key', 'label', 'matched', 'would_change', 'conflicts', 'skipped'], properties: [new OA\Property(property: 'key', type: 'string'), new OA\Property(property: 'label', type: 'string'), new OA\Property(property: 'matched', type: 'integer'), new OA\Property(property: 'would_change', type: 'integer'), new OA\Property(property: 'conflicts', type: 'integer'), new OA\Property(property: 'skipped', type: 'integer')], type: 'object')),
            new OA\Property(property: 'by_responsibility_center', type: 'array', items: new OA\Items(required: ['key', 'label', 'matched', 'would_change', 'conflicts', 'skipped'], properties: [new OA\Property(property: 'key', type: 'string'), new OA\Property(property: 'label', type: 'string'), new OA\Property(property: 'matched', type: 'integer'), new OA\Property(property: 'would_change', type: 'integer'), new OA\Property(property: 'conflicts', type: 'integer'), new OA\Property(property: 'skipped', type: 'integer')], type: 'object')),
        ], type: 'object'),
        new OA\Property(property: 'all_rub', description: 'Все строки в RUB — «Сумма, ₽» в заголовке, валюта в ячейках не нужна', type: 'boolean'),
        new OA\Property(property: 'preview', ref: new Model(type: CashAutoRulePreviewView::class)),
        new OA\Property(property: 'rows', description: 'Совпавшие операции, не больше limit', type: 'array', items: new OA\Items(
            required: ['transaction', 'muted', 'plan', 'status', 'fields'],
            properties: [
                new OA\Property(property: 'transaction', required: ['id', 'occurred_at', 'account_name', 'amount', 'currency', 'category_name', 'project_name', 'responsibility_center_label', 'counterparty_name', 'description'], properties: [
                    new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                    new OA\Property(property: 'occurred_at', type: 'string', format: 'date'),
                    new OA\Property(property: 'account_name', type: 'string'),
                    new OA\Property(property: 'amount', description: 'Как в БД, без знака', type: 'string'),
                    new OA\Property(property: 'currency', type: 'string'),
                    new OA\Property(property: 'category_name', type: 'string', nullable: true),
                    new OA\Property(property: 'project_name', type: 'string', nullable: true),
                    new OA\Property(property: 'responsibility_center_label', type: 'string', nullable: true),
                    new OA\Property(property: 'counterparty_name', type: 'string', nullable: true),
                    new OA\Property(property: 'description', type: 'string', nullable: true),
                ], type: 'object'),
                new OA\Property(property: 'muted', description: 'Пропущена или правило не победитель — строка приглушена', type: 'boolean'),
                new OA\Property(property: 'plan', description: 'Пустой changes — «Без изменений»', required: ['changes', 'category_issue', 'pair_issue'], properties: [
                    new OA\Property(property: 'changes', type: 'array', items: new OA\Items(required: ['field', 'label', 'from', 'to'], properties: [
                        new OA\Property(property: 'field', type: 'string'),
                        new OA\Property(property: 'label', type: 'string'),
                        new OA\Property(property: 'from', description: 'Текущее значение или «Не задано»', type: 'string'),
                        new OA\Property(property: 'to', type: 'string'),
                    ], type: 'object')),
                    new OA\Property(property: 'category_issue', description: '«Статья пропущена. …»', type: 'string', nullable: true),
                    new OA\Property(property: 'pair_issue', required: ['code', 'label'], properties: [
                        new OA\Property(property: 'code', type: 'string'),
                        new OA\Property(property: 'label', type: 'string'),
                    ], type: 'object', nullable: true),
                ], type: 'object'),
                new OA\Property(property: 'status', required: ['code', 'label', 'tone', 'notes'], properties: [
                    new OA\Property(property: 'code', type: 'string', enum: ['skipped', 'rule_disabled', 'winner', 'conflict', 'not_applied']),
                    new OA\Property(property: 'label', description: 'Текст бейджа', type: 'string'),
                    new OA\Property(property: 'tone', type: 'string', enum: ['success', 'danger', 'warning', 'secondary']),
                    new OA\Property(property: 'notes', description: 'Строки под бейджем', type: 'array', items: new OA\Items(type: 'string')),
                ], type: 'object'),
                new OA\Property(property: 'fields', description: 'Правила по полям: «Статья — правило «…»» или «Статья: конфликт правил — …»', type: 'array', items: new OA\Items(required: ['field', 'text', 'conflict'], properties: [
                    new OA\Property(property: 'field', type: 'string'),
                    new OA\Property(property: 'text', type: 'string'),
                    new OA\Property(property: 'conflict', type: 'boolean'),
                ], type: 'object')),
            ],
            type: 'object',
        )),
    ],
)]
final readonly class CashAutoRuleCheckResponse
{
    /** @param array<string, mixed> $body */
    private function __construct(private array $body)
    {
    }

    public static function fromPreview(CashTransactionAutoRule $rule, CashTransactionAutoRulePreviewFilter $filter, CashTransactionAutoRulePreviewResult $preview): self
    {
        $alerts = [];
        if ([] !== $rule->duplicateConditions()) {
            $alerts[] = ['level' => 'warning', 'message' => 'Показан результат без повторяющихся условий. До подтверждения новой версии действует прежний порядок выбора правила.'];
        }
        if (CashTransactionAutoRuleMode::DISABLED === $rule->getMode()) {
            $alerts[] = ['level' => 'warning', 'message' => 'Правило выключено. Доступен только предпросмотр.'];
        } elseif (CashTransactionAutoRuleMode::SUGGEST === $rule->getMode()) {
            $alerts[] = ['level' => 'info', 'message' => 'Правило предлагает статью. Назначение подтверждает финансист.'];
        }
        $summary = $preview->summary;
        $changes = [];
        foreach (CashAutoRulePreviewImpact::FIELDS as $field => $label) {
            $changes[] = ['field' => $field, 'label' => $label, 'count' => $preview->changesByField[$field]];
        }
        $allRub = true;
        foreach ($preview->rows as $row) {
            $allRub = $allRub && 'RUB' === $row['transaction']->getCurrency();
        }

        return new self([
            'rule' => [
                'id' => (string) $rule->getId(),
                'name' => $rule->getName(),
                'priority' => $rule->getPriority(),
                'mode' => $rule->getMode()->value,
                'mode_label' => $rule->getMode()->label(),
            ],
            'filter' => ['date_from' => $filter->dateFrom->format('Y-m-d'), 'date_to' => $filter->dateTo->format('Y-m-d'), 'limit' => $filter->limit],
            'alerts' => $alerts,
            'summary' => [
                'scanned' => $summary['scanned'], 'matched' => $summary['matched'], 'would_change' => $summary['wouldChange'],
                'no_change' => $summary['noChange'], 'skipped' => $summary['skipped'], 'conflicts' => $summary['conflicts'],
            ],
            'changes_by_field' => $changes,
            'breakdowns' => [
                'by_month' => self::breakdown($preview->byMonth),
                'by_currency' => self::breakdown($preview->byCurrency),
                'by_category' => self::breakdown($preview->byCategory),
                'by_project' => self::breakdown($preview->byProject),
                'by_responsibility_center' => self::breakdown($preview->byResponsibilityCenter),
            ],
            'all_rub' => $allRub,
            'preview' => CashAutoRulePreviewView::fromResult($preview)->toArray(),
            'rows' => array_map(
                static fn (array $row): array => self::row($rule, $row['transaction'], $row['skipReason'], $row['match'], $row['plan'], $preview->responsibilityCenterLabels),
                $preview->rows,
            ),
        ]);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->body;
    }

    /**
     * @param list<array{key: string, label: string, matched: int, wouldChange: int, conflicts: int, skipped: int}> $rows
     *
     * @return list<array{key: string, label: string, matched: int, would_change: int, conflicts: int, skipped: int}>
     */
    private static function breakdown(array $rows): array
    {
        return array_map(static fn (array $row): array => [
            'key' => $row['key'], 'label' => $row['label'], 'matched' => $row['matched'],
            'would_change' => $row['wouldChange'], 'conflicts' => $row['conflicts'], 'skipped' => $row['skipped'],
        ], $rows);
    }

    /**
     * @param array<string, string> $centers
     *
     * @return array<string, mixed>
     */
    private static function row(
        CashTransactionAutoRule $rule,
        CashTransaction $transaction,
        ?CashTransactionAutoRuleSkipReason $skipReason,
        CashTransactionAutoRuleMatchResult $match,
        ?CashTransactionAutoRuleApplicationPlan $plan,
        array $centers,
    ): array {
        $centerId = $transaction->getResponsibilityCenterId();
        $isWinner = $match->isWinner($rule);
        $winner = $match->rule;
        [$code, $label, $tone, $notes] = match (true) {
            null !== $skipReason => ['skipped', $skipReason->label(), 'warning', []],
            !$rule->isActive() => ['rule_disabled', 'Правило выключено', 'secondary', null === $winner ? [] : ['Победитель: '.$winner->getName()]],
            $isWinner => ['winner', 'Победитель', 'success', $match->hasConflict() ? ['Конфликтующие поля будут пропущены'] : []],
            $match->isConflictingRule($rule) => ['conflict', 'Конфликт', 'danger', array_map(
                static fn (CashTransactionAutoRule $other): string => \sprintf('%s (%d)', $other->getName(), $other->getPriority()),
                $match->conflictingRules,
            )],
            null !== $winner => ['not_applied', 'Не применяется', 'warning', [\sprintf('Победитель: %s (%d)', $winner->getName(), $winner->getPriority())]],
            default => ['not_applied', 'Не применяется', 'secondary', []],
        };
        $fields = [];
        foreach (CashAutoRulePreviewImpact::FIELDS as $field => $fieldLabel) {
            if (isset($match->conflicts[$field])) {
                $names = array_map(static fn (CashTransactionAutoRule $other): string => $other->getName(), $match->conflicts[$field]);
                $fields[] = ['field' => $field, 'text' => $fieldLabel.': конфликт правил — '.implode(', ', $names), 'conflict' => true];
            } elseif (isset($match->winners[$field])) {
                $fields[] = ['field' => $field, 'text' => $fieldLabel.' — правило «'.$match->winners[$field]->getName().'»', 'conflict' => false];
            }
        }
        $changes = [];
        foreach (array_keys($plan->changes ?? []) as $field) {
            [$from, $to] = match ($field) {
                'cashflowCategory' => [$transaction->getCashflowCategory()?->getName(), $plan?->cashflowCategory?->getName()],
                'projectDirection' => [$transaction->getProjectDirection()?->getName(), $plan?->projectDirection?->getName()],
                'responsibilityCenterId' => [self::center($centerId, $centers), self::center($plan?->responsibilityCenterId, $centers)],
                'counterparty' => [$transaction->getCounterparty()?->getName(), $plan?->counterparty?->getName()],
                default => [null, null],
            };
            if (isset(CashAutoRulePreviewImpact::FIELDS[$field])) {
                $changes[] = ['field' => $field, 'label' => CashAutoRulePreviewImpact::FIELDS[$field], 'from' => $from ?? 'Не задано', 'to' => (string) $to];
            }
        }

        return [
            'transaction' => [
                'id' => (string) $transaction->getId(),
                'occurred_at' => $transaction->getOccurredAt()->format('Y-m-d'),
                'account_name' => $transaction->getMoneyAccount()->getName(),
                'amount' => $transaction->getAmount(),
                'currency' => $transaction->getCurrency(),
                'category_name' => $transaction->getCashflowCategory()?->getName(),
                'project_name' => $transaction->getProjectDirection()?->getName(),
                'responsibility_center_label' => self::center($centerId, $centers),
                'counterparty_name' => $transaction->getCounterparty()?->getName(),
                'description' => $transaction->getDescription(),
            ],
            'muted' => null !== $skipReason || !$isWinner,
            'plan' => [
                'changes' => $changes,
                'category_issue' => null === $plan?->categoryIssue ? null : 'Статья пропущена. '.$plan->categoryIssue,
                'pair_issue' => null === $plan?->pairIssue ? null : ['code' => $plan->pairIssue->value, 'label' => $plan->pairIssue->label()],
            ],
            'status' => ['code' => $code, 'label' => $label, 'tone' => $tone, 'notes' => $notes],
            'fields' => $fields,
        ];
    }

    /** @param array<string, string> $centers */
    private static function center(?string $id, array $centers): ?string
    {
        return null === $id || '' === $id ? null : ($centers[$id] ?? $id);
    }
}

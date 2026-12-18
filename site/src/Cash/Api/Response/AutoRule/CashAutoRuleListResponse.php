<?php

declare(strict_types=1);

namespace App\Cash\Api\Response\AutoRule;

use App\Cash\Application\DTO\CashAutoRuleQualityCounts;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Enum\Transaction\CashAutoRuleQualityMetric;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Http\CashAutoRuleListPage;
use App\Cash\Http\CashAutoRuleListView;
use OpenApi\Attributes as OA;

/** Страница списка автоправил: строки с готовыми подписями, показатели по всем версиям, фильтры и варианты. */
#[OA\Schema(
    schema: 'CashAutoRuleListResponse',
    required: ['items', 'total', 'page', 'limit', 'has_any_rule', 'observed_since', 'observation_note', 'filters', 'metrics', 'options', 'can_write'],
    properties: [
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(
            required: ['id', 'name', 'priority', 'revision', 'mode', 'mode_label', 'action', 'legacy_update', 'operation_type', 'operation_type_label', 'conditions_text', 'category_issue', 'duplicate_conditions', 'usage', 'category', 'counterparty', 'project', 'responsibility_center', 'revisions'],
            properties: [
                new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'name', type: 'string'),
                new OA\Property(property: 'priority', type: 'integer'),
                new OA\Property(property: 'revision', description: 'Текущая версия', type: 'integer'),
                new OA\Property(property: 'mode', type: 'string', enum: ['disabled', 'suggest', 'automatic']),
                new OA\Property(property: 'mode_label', type: 'string'),
                new OA\Property(property: 'action', type: 'string', enum: ['FILL', 'UPDATE']),
                new OA\Property(property: 'legacy_update', description: 'Бейдж «legacy UPDATE»', type: 'boolean'),
                new OA\Property(property: 'operation_type', description: 'Бейдж — если не ANY', type: 'string', enum: ['INFLOW', 'OUTFLOW', 'ANY']),
                new OA\Property(property: 'operation_type_label', type: 'string'),
                new OA\Property(property: 'conditions_text', description: 'Условия через « · » или «Без условий»', type: 'string'),
                new OA\Property(property: 'category_issue', description: 'Проблема статьи ДДС', type: 'string', nullable: true),
                new OA\Property(property: 'duplicate_conditions', description: 'Показать «Повторяются условия…»', type: 'boolean'),
                new OA\Property(property: 'usage', description: '«Нет совпадений…» / «Есть совпадения без назначений»', type: 'string', nullable: true),
                new OA\Property(property: 'category', required: ['id', 'name'], properties: [
                    new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                    new OA\Property(property: 'name', type: 'string'),
                ], type: 'object', nullable: true),
                new OA\Property(property: 'counterparty', required: ['id', 'name'], properties: [
                    new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                    new OA\Property(property: 'name', type: 'string'),
                ], type: 'object', nullable: true),
                new OA\Property(property: 'project', required: ['id', 'name'], properties: [
                    new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                    new OA\Property(property: 'name', type: 'string'),
                ], type: 'object', nullable: true),
                new OA\Property(property: 'responsibility_center', description: 'label — «Имя [КОД]» или «ЦФО недоступен или архивирован»', required: ['id', 'label'], properties: [
                    new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                    new OA\Property(property: 'label', type: 'string'),
                ], type: 'object', nullable: true),
                new OA\Property(property: 'revisions', description: 'Показатели за период по версиям, от новой к старой; текущая версия есть всегда', type: 'array', items: new OA\Items(
                    required: ['revision', 'assigned', 'corrected', 'conflicts', 'confirmed', 'unknown', 'matched'],
                    properties: [
                        new OA\Property(property: 'revision', type: 'integer'),
                        new OA\Property(property: 'assigned', type: 'integer'),
                        new OA\Property(property: 'corrected', type: 'integer'),
                        new OA\Property(property: 'conflicts', type: 'integer'),
                        new OA\Property(property: 'confirmed', type: 'integer'),
                        new OA\Property(property: 'unknown', type: 'integer'),
                        new OA\Property(property: 'matched', type: 'integer'),
                    ],
                    type: 'object',
                )),
            ],
            type: 'object',
        )),
        new OA\Property(property: 'total', type: 'integer'),
        new OA\Property(property: 'page', description: 'Страница вне диапазона прижата к последней', type: 'integer'),
        new OA\Property(property: 'limit', type: 'integer'),
        new OA\Property(property: 'has_any_rule', description: 'false — «Автоправил пока нет», true при пустой странице — «По заданным условиям ничего не найдено»', type: 'boolean'),
        new OA\Property(property: 'observed_since', type: 'string', format: 'date', nullable: true),
        new OA\Property(property: 'observation_note', description: 'Примечание об учёте конфликтов к периоду', type: 'string', nullable: true),
        new OA\Property(property: 'filters', description: 'Применённые фильтры; период — уже с умолчаниями', required: ['category', 'include_children', 'action', 'operation_type', 'status', 'q', 'from', 'to'], properties: [
            new OA\Property(property: 'category', type: 'string', nullable: true),
            new OA\Property(property: 'include_children', type: 'boolean'),
            new OA\Property(property: 'action', type: 'string', nullable: true),
            new OA\Property(property: 'operation_type', type: 'string', nullable: true),
            new OA\Property(property: 'status', type: 'string', enum: ['active', 'disabled', 'all']),
            new OA\Property(property: 'q', type: 'string'),
            new OA\Property(property: 'from', type: 'string', format: 'date'),
            new OA\Property(property: 'to', type: 'string', format: 'date'),
        ], type: 'object'),
        new OA\Property(property: 'metrics', description: 'Колонки показателей', type: 'array', items: new OA\Items(required: ['value', 'label', 'short_label'], properties: [
            new OA\Property(property: 'value', type: 'string', enum: ['assigned', 'corrected', 'conflicts']),
            new OA\Property(property: 'label', type: 'string'),
            new OA\Property(property: 'short_label', type: 'string'),
        ], type: 'object')),
        new OA\Property(property: 'options', required: ['status', 'action', 'operation_type'], properties: [
            new OA\Property(property: 'status', type: 'array', items: new OA\Items(required: ['value', 'label'], properties: [new OA\Property(property: 'value', type: 'string'), new OA\Property(property: 'label', type: 'string')], type: 'object')),
            new OA\Property(property: 'action', type: 'array', items: new OA\Items(required: ['value', 'label'], properties: [new OA\Property(property: 'value', type: 'string'), new OA\Property(property: 'label', type: 'string')], type: 'object')),
            new OA\Property(property: 'operation_type', type: 'array', items: new OA\Items(required: ['value', 'label'], properties: [new OA\Property(property: 'value', type: 'string'), new OA\Property(property: 'label', type: 'string')], type: 'object')),
        ], type: 'object'),
        new OA\Property(property: 'can_write', description: 'Есть право изменять правила (кнопки «Добавить», «Отключить», «Удалить»)', type: 'boolean'),
    ],
)]
final readonly class CashAutoRuleListResponse
{
    /** @param array<string, mixed> $body */
    private function __construct(private array $body)
    {
    }

    public static function fromView(CashAutoRuleListView $view, bool $canWrite): self
    {
        $observedSince = $view->observedSince;

        return new self([
            'items' => array_map(static fn (CashTransactionAutoRule $rule): array => self::row($rule, $view), $view->items),
            'total' => $view->pager->getNbResults(),
            'page' => $view->pager->getCurrentPage(),
            'limit' => $view->pager->getMaxPerPage(),
            'has_any_rule' => $view->hasAnyRule,
            'observed_since' => $observedSince?->format('Y-m-d'),
            'observation_note' => match (true) {
                null === $observedSince => 'Учёт конфликтов начнётся при первой обработке операции.',
                $view->period->from < $observedSince => 'Конфликты учитываются с '.$observedSince->format('d.m.Y').'.',
                default => null,
            },
            'filters' => [
                'category' => self::blankToNull($view->filters['category']),
                'include_children' => '1' === $view->filters['includeChildren'],
                'action' => self::blankToNull($view->filters['action']),
                'operation_type' => self::blankToNull($view->filters['operationType']),
                'status' => $view->filters['status'],
                'q' => $view->filters['q'],
                'from' => $view->filters['from'],
                'to' => $view->filters['to'],
            ],
            'metrics' => array_map(static fn (CashAutoRuleQualityMetric $metric): array => [
                'value' => $metric->value, 'label' => $metric->label(), 'short_label' => $metric->shortLabel(),
            ], CashAutoRuleListPage::QUALITY_METRICS),
            'options' => [
                'status' => CashAutoRuleListPage::statusOptions(),
                'action' => CashAutoRuleListPage::actionOptions(),
                'operation_type' => CashAutoRuleListPage::operationOptions(),
            ],
            'can_write' => $canWrite,
        ]);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->body;
    }

    /** @return array<string, mixed> */
    private static function row(CashTransactionAutoRule $rule, CashAutoRuleListView $view): array
    {
        $id = (string) $rule->getId();
        $category = $rule->getCashflowCategory();
        $counterparty = $rule->getCounterparty();
        $project = $rule->getProjectDirection();
        $centerId = $rule->getResponsibilityCenterId();
        $centerLabel = CashAutoRuleListPage::centerLabel($centerId, $view->centerLabels);
        $revisions = [];
        foreach ($view->counts[$id] ?? [] as $revision => $counts) {
            $revisions[] = ['revision' => $revision, ...self::counts($counts)];
        }

        return [
            'id' => $id,
            'name' => $rule->getName(),
            'priority' => $rule->getPriority(),
            'revision' => $rule->getRevision(),
            'mode' => $rule->getMode()->value,
            'mode_label' => $rule->getMode()->label(),
            'action' => $rule->getAction()->value,
            'legacy_update' => CashTransactionAutoRuleAction::UPDATE === $rule->getAction(),
            'operation_type' => $rule->getOperationType()->value,
            'operation_type_label' => $rule->getOperationType()->label(),
            'conditions_text' => CashAutoRuleListPage::conditionsText($rule),
            'category_issue' => $view->categoryIssues[$id] ?? null,
            'duplicate_conditions' => [] !== $rule->duplicateConditions(),
            'usage' => $view->usage[$id] ?? null,
            'category' => null === $category ? null : ['id' => (string) $category->getId(), 'name' => $category->getName()],
            'counterparty' => null === $counterparty ? null : ['id' => (string) $counterparty->getId(), 'name' => $counterparty->getName()],
            'project' => null === $project ? null : ['id' => (string) $project->getId(), 'name' => $project->getName()],
            'responsibility_center' => null === $centerId || null === $centerLabel ? null : ['id' => $centerId, 'label' => $centerLabel],
            'revisions' => $revisions,
        ];
    }

    /** @return array{assigned: int, corrected: int, conflicts: int, confirmed: int, unknown: int, matched: int} */
    private static function counts(CashAutoRuleQualityCounts $counts): array
    {
        return [
            'assigned' => $counts->assigned, 'corrected' => $counts->corrected, 'conflicts' => $counts->conflicts,
            'confirmed' => $counts->confirmed, 'unknown' => $counts->unknown, 'matched' => $counts->matched,
        ];
    }

    private static function blankToNull(?string $value): ?string
    {
        return null === $value || '' === $value ? null : $value;
    }
}

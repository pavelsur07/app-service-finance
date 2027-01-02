<?php

declare(strict_types=1);

namespace App\Cash\Api\Response\AutoRule;

use App\Cash\Api\Request\CashAutoRuleFormValues;
use App\Cash\Application\Service\Category\CashflowCategoryTreeBuilder;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator;
use App\Company\Entity\ProjectDirection;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Component\Form\ChoiceList\View\ChoiceView;
use Symfony\Component\Form\FormView;

/**
 * Форма правила для острова: значения (как их подготовили бы страницы new/edit), варианты выбора и
 * подписи — из той же `CashTransactionAutoRuleType`, операция-источник.
 */
#[OA\Schema(
    schema: 'CashAutoRuleFormResponse',
    required: ['rule_id', 'title', 'can_write', 'values', 'counterparties', 'source_transaction', 'source_batch', 'labels', 'condition_labels', 'options'],
    properties: [
        new OA\Property(property: 'rule_id', description: 'Правило для правки; null — новое', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'title', type: 'string', enum: ['Новое автоправило', 'Изменить автоправило']),
        new OA\Property(property: 'can_write', type: 'boolean'),
        new OA\Property(property: 'values', ref: new Model(type: CashAutoRuleFormValues::class)),
        new OA\Property(property: 'counterparties', description: 'Подписи контрагентов из values (и архивных)', type: 'array', items: new OA\Items(ref: new Model(type: CashAutoRuleFormOption::class))),
        new OA\Property(property: 'source_transaction', description: 'Карточка «Операция-источник» (fromTransaction)', required: ['id', 'occurred_at', 'account_name', 'amount', 'currency', 'direction', 'counterparty_name', 'description'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'occurred_at', type: 'string', format: 'date'),
            new OA\Property(property: 'account_name', type: 'string'),
            new OA\Property(property: 'amount', description: 'Положительная сумма; знак — direction', type: 'string'),
            new OA\Property(property: 'currency', type: 'string'),
            new OA\Property(property: 'direction', type: 'string', enum: ['INFLOW', 'OUTFLOW']),
            new OA\Property(property: 'counterparty_name', description: 'null — «Не распознан»', type: 'string', nullable: true),
            new OA\Property(property: 'description', description: 'null — «—»', type: 'string', nullable: true),
        ], type: 'object', nullable: true),
        new OA\Property(property: 'source_batch', description: 'Карточка «Назначение-источник» (fromBatch); examples — операции того же контрагента с другой статьёй или без неё', required: ['id', 'category_name', 'count', 'examples'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'category_name', type: 'string'),
            new OA\Property(property: 'count', type: 'integer'),
            new OA\Property(property: 'examples', type: 'array', items: new OA\Items(required: ['id', 'occurred_at', 'description', 'category_name', 'matches'], properties: [
                new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'occurred_at', type: 'string', format: 'date'),
                new OA\Property(property: 'description', type: 'string', nullable: true),
                new OA\Property(property: 'category_name', type: 'string', nullable: true),
                new OA\Property(property: 'matches', description: 'Черновик взял бы и эту операцию', type: 'boolean'),
            ], type: 'object')),
        ], type: 'object', nullable: true),
        new OA\Property(property: 'labels', description: 'Подписи полей формы по имени поля (ключи как в fields ошибок 422)', type: 'object', additionalProperties: new OA\AdditionalProperties(ref: new Model(type: CashAutoRuleFormLabel::class))),
        new OA\Property(property: 'condition_labels', description: 'Подписи полей условия', type: 'object', additionalProperties: new OA\AdditionalProperties(ref: new Model(type: CashAutoRuleFormLabel::class))),
        new OA\Property(property: 'options', required: ['modes', 'actions', 'operation_types', 'comparison_versions', 'categories', 'projects', 'responsibility_centers', 'money_accounts', 'groups', 'fields', 'operators'], properties: [
            new OA\Property(property: 'modes', type: 'array', items: new OA\Items(ref: new Model(type: CashAutoRuleFormOption::class))),
            new OA\Property(property: 'actions', description: 'UPDATE — только если правило уже UPDATE; один вариант — поле скрыто', type: 'array', items: new OA\Items(ref: new Model(type: CashAutoRuleFormOption::class))),
            new OA\Property(property: 'operation_types', description: 'Отток, Приток, Любое', type: 'array', items: new OA\Items(ref: new Model(type: CashAutoRuleFormOption::class))),
            new OA\Property(property: 'comparison_versions', type: 'array', items: new OA\Items(required: ['value', 'label'], properties: [
                new OA\Property(property: 'value', type: 'integer', enum: [1, 2]),
                new OA\Property(property: 'label', type: 'string'),
            ], type: 'object')),
            new OA\Property(property: 'categories', description: 'Статьи в порядке дерева', type: 'array', items: new OA\Items(required: ['id', 'name', 'level', 'parent_id', 'flow', 'disabled'], properties: [
                new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'name', type: 'string'),
                new OA\Property(property: 'level', type: 'integer'),
                new OA\Property(property: 'parent_id', type: 'string', format: 'uuid', nullable: true),
                new OA\Property(property: 'flow', description: 'Направление статьи для фильтра по типу операции', type: 'string', enum: ['in', 'out', 'both']),
                new OA\Property(property: 'disabled', description: 'Группа — выбрать нельзя (кроме сохранённого значения)', type: 'boolean'),
            ], type: 'object')),
            new OA\Property(property: 'projects', type: 'array', items: new OA\Items(required: ['id', 'name', 'level', 'parent_id', 'disabled'], properties: [
                new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'name', type: 'string'),
                new OA\Property(property: 'level', type: 'integer'),
                new OA\Property(property: 'parent_id', type: 'string', format: 'uuid', nullable: true),
                new OA\Property(property: 'disabled', description: 'Узел с дочерними — выбрать нельзя', type: 'boolean'),
            ], type: 'object')),
            new OA\Property(property: 'responsibility_centers', description: '«Имя [КОД]»; сохранённый архивный — « — архив, только сохранение»', type: 'array', items: new OA\Items(ref: new Model(type: CashAutoRuleFormOption::class))),
            new OA\Property(property: 'money_accounts', description: '«Имя (ВАЛ)»', type: 'array', items: new OA\Items(ref: new Model(type: CashAutoRuleFormOption::class))),
            new OA\Property(property: 'groups', type: 'array', items: new OA\Items(ref: new Model(type: CashAutoRuleFormOption::class))),
            new OA\Property(property: 'fields', description: 'Поля условия и операторы по версии сравнения; пустой список — поле недоступно в версии', type: 'array', items: new OA\Items(required: ['value', 'label', 'legacy_operators', 'normalized_operators'], properties: [
                new OA\Property(property: 'value', type: 'string'),
                new OA\Property(property: 'label', type: 'string'),
                new OA\Property(property: 'legacy_operators', description: 'Версия 1', type: 'array', items: new OA\Items(type: 'string')),
                new OA\Property(property: 'normalized_operators', description: 'Версия 2', type: 'array', items: new OA\Items(type: 'string')),
            ], type: 'object')),
            new OA\Property(property: 'operators', type: 'array', items: new OA\Items(required: ['value', 'label', 'valueless', 'phrase_list'], properties: [
                new OA\Property(property: 'value', type: 'string'),
                new OA\Property(property: 'label', type: 'string'),
                new OA\Property(property: 'valueless', description: 'Без значения (Пусто, Заполнено)', type: 'boolean'),
                new OA\Property(property: 'phrase_list', description: 'Фразы по одной на строку', type: 'boolean'),
            ], type: 'object')),
        ], type: 'object'),
    ],
)]
final readonly class CashAutoRuleFormResponse
{
    /** @param array<string, mixed> $body */
    private function __construct(private array $body)
    {
    }

    /**
     * @param list<CashflowCategory> $categories
     * @param list<ProjectDirection> $projects
     * @param array<string, bool> $selectable
     * @param array<string, string> $counterparties id => подпись
     * @param array{id: string, category_name: string, count: int, examples: list<array{id: string, occurred_at: string, description: string|null, category_name: string|null, matches: bool}>}|null $batch
     */
    public static function build(
        ?string $ruleId,
        CashTransactionAutoRule $draft,
        FormView $form,
        array $categories,
        array $projects,
        array $selectable,
        array $counterparties,
        ?CashTransaction $source,
        ?array $batch,
        bool $canWrite,
    ): self {
        $condition = $form['conditions']->vars['prototype'];
        \assert($condition instanceof FormView);
        $currentCategory = $draft->getCashflowCategory()?->getId();

        return new self([
            'rule_id' => $ruleId,
            'title' => null === $ruleId ? 'Новое автоправило' : 'Изменить автоправило',
            'can_write' => $canWrite,
            'values' => CashAutoRuleFormValues::fromRule($draft),
            'counterparties' => array_map(static fn (string $id, string $label): array => ['value' => $id, 'label' => $label], array_keys($counterparties), array_values($counterparties)),
            'source_transaction' => null === $source ? null : [
                'id' => (string) $source->getId(),
                'occurred_at' => $source->getOccurredAt()->format('Y-m-d'),
                'account_name' => $source->getMoneyAccount()->getName(),
                'amount' => $source->getAmount(),
                'currency' => $source->getCurrency(),
                'direction' => $source->getDirection()->value,
                'counterparty_name' => $source->getCounterparty()?->getName(),
                'description' => $source->getDescription(),
            ],
            'source_batch' => $batch,
            'labels' => self::labels($form, ['name', 'priority', 'mode', 'action', 'operationType', 'cashflowCategory', 'counterparty', 'projectDirection', 'responsibilityCenterId', 'comparisonVersion', 'conditions']),
            'condition_labels' => self::labels($condition, ['group', 'field', 'operator', 'counterparty', 'moneyAccount', 'value', 'valueTo']),
            'options' => [
                'modes' => self::choices($form['mode']),
                'actions' => self::choices($form['action']),
                'operation_types' => self::choices($form['operationType']),
                'comparison_versions' => array_map(
                    static fn (array $choice): array => ['value' => (int) $choice['value'], 'label' => $choice['label']],
                    self::choices($form['comparisonVersion']),
                ),
                'categories' => array_map(static fn (CashflowCategory $category): array => [
                    'id' => (string) $category->getId(),
                    'name' => $category->getName(),
                    'level' => $category->getLevel(),
                    'parent_id' => $category->getParent()?->getId(),
                    'flow' => CashflowCategoryTreeBuilder::flow($category),
                    'disabled' => !$category->getChildren()->isEmpty() && $category->getId() !== $currentCategory,
                ], $categories),
                'projects' => array_map(static fn (ProjectDirection $project): array => [
                    'id' => (string) $project->getId(),
                    'name' => $project->getName(),
                    'level' => $project->getLevel(),
                    'parent_id' => $project->getParent()?->getId(),
                    'disabled' => !($selectable[(string) $project->getId()] ?? false),
                ], $projects),
                'responsibility_centers' => self::choices($form['responsibilityCenterId']),
                'money_accounts' => self::choices($condition['moneyAccount']),
                'groups' => self::choices($condition['group']),
                'fields' => array_map(static function (array $choice): array {
                    $field = CashTransactionAutoRuleConditionField::from($choice['value']);
                    $values = static fn (array $operators): array => array_map(static fn (CashTransactionAutoRuleConditionOperator $operator): string => $operator->value, $operators);

                    return $choice + ['legacy_operators' => $values($field->operators(false)), 'normalized_operators' => $values($field->operators(true))];
                }, self::choices($condition['field'])),
                'operators' => array_map(static fn (ChoiceView $choice): array => [
                    'value' => $choice->value,
                    'label' => self::label($choice),
                    'valueless' => '1' === ($choice->attr['data-valueless'] ?? null),
                    'phrase_list' => '1' === ($choice->attr['data-phrase-list'] ?? null),
                ], self::choiceViews($condition['operator'])),
            ],
        ]);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->body;
    }

    /** @return list<array{value: string, label: string}> */
    private static function choices(FormView $field): array
    {
        return array_map(static fn (ChoiceView $choice): array => ['value' => $choice->value, 'label' => self::label($choice)], self::choiceViews($field));
    }

    /** Подписи вариантов формы — строки; иное (перевод, false) не ожидается. */
    private static function label(ChoiceView $choice): string
    {
        return \is_string($choice->label) ? $choice->label : '';
    }

    /** @return list<ChoiceView> */
    private static function choiceViews(FormView $field): array
    {
        return array_values(array_filter($field->vars['choices'] ?? [], static fn (mixed $choice): bool => $choice instanceof ChoiceView));
    }

    /**
     * @param list<string> $names
     *
     * @return array<string, array{label: ?string, help: ?string, placeholder: ?string}>
     */
    private static function labels(FormView $form, array $names): array
    {
        $labels = [];
        foreach ($names as $name) {
            $vars = $form[$name]->vars;
            $labels[$name] = [
                'label' => \is_string($vars['label'] ?? null) ? $vars['label'] : null,
                'help' => \is_string($vars['help'] ?? null) ? $vars['help'] : null,
                'placeholder' => \is_string($vars['placeholder'] ?? null) ? $vars['placeholder'] : null,
            ];
        }

        return $labels;
    }
}

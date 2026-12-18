<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use OpenApi\Attributes as OA;

/**
 * Значения формы автоправила в JSON API — snake_case-зеркало полей `CashTransactionAutoRuleType`:
 * правило → `values` (GET /api/cash/auto-rules/form) и `values` → данные формы (preview/save).
 * Ссылки — id строкой, перечисления — их значения. Пусто или нет ключа — поле не выбрано,
 * как неотправленное поле HTML-формы.
 */
#[OA\Schema(
    schema: 'CashAutoRuleFormValues',
    required: ['name', 'priority', 'mode', 'action', 'operation_type', 'comparison_version', 'cashflow_category_id', 'counterparty_id', 'project_direction_id', 'responsibility_center_id', 'conditions'],
    properties: [
        new OA\Property(property: 'name', description: 'Поле формы name', type: 'string'),
        new OA\Property(property: 'priority', description: 'priority', type: 'integer', nullable: true),
        new OA\Property(property: 'mode', description: 'mode', type: 'string', enum: ['disabled', 'suggest', 'automatic']),
        new OA\Property(property: 'action', description: 'action', type: 'string', enum: ['FILL', 'UPDATE']),
        new OA\Property(property: 'operation_type', description: 'operationType', type: 'string', enum: ['OUTFLOW', 'INFLOW', 'ANY']),
        new OA\Property(property: 'comparison_version', description: 'comparisonVersion', type: 'integer', enum: [1, 2]),
        new OA\Property(property: 'cashflow_category_id', description: 'cashflowCategory', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'counterparty_id', description: 'counterparty', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'project_direction_id', description: 'projectDirection', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'responsibility_center_id', description: 'responsibilityCenterId', type: 'string', nullable: true),
        new OA\Property(property: 'conditions', description: 'conditions — по порядку, индекс в списке = индекс в путях ошибок', type: 'array', items: new OA\Items(
            required: ['group', 'field', 'operator', 'counterparty_id', 'money_account_id', 'value', 'value_to'],
            properties: [
                new OA\Property(property: 'group', type: 'string', enum: ['REQUIRED', 'ALTERNATIVE', 'EXCLUSION']),
                new OA\Property(property: 'field', description: 'Значение CashTransactionAutoRuleConditionField', type: 'string'),
                new OA\Property(property: 'operator', description: 'Значение CashTransactionAutoRuleConditionOperator', type: 'string'),
                new OA\Property(property: 'counterparty_id', description: 'counterparty — для COUNTERPARTY и MERCHANT_COUNTERPARTY', type: 'string', format: 'uuid', nullable: true),
                new OA\Property(property: 'money_account_id', description: 'moneyAccount — для MONEY_ACCOUNT', type: 'string', format: 'uuid', nullable: true),
                new OA\Property(property: 'value', description: 'value; фразы ANY_PHRASE/NONE_PHRASES — по одной на строку', type: 'string', nullable: true),
                new OA\Property(property: 'value_to', description: 'valueTo — верхняя граница BETWEEN', type: 'string', nullable: true),
            ],
            type: 'object',
        )),
    ],
)]
final readonly class CashAutoRuleFormValues
{
    /** Ключ `values` → имя поля формы. */
    public const FIELDS = [
        'name' => 'name',
        'priority' => 'priority',
        'mode' => 'mode',
        'action' => 'action',
        'operation_type' => 'operationType',
        'comparison_version' => 'comparisonVersion',
        'cashflow_category_id' => 'cashflowCategory',
        'counterparty_id' => 'counterparty',
        'project_direction_id' => 'projectDirection',
        'responsibility_center_id' => 'responsibilityCenterId',
    ];
    /** Ключ условия → имя поля формы условия. */
    public const CONDITION_FIELDS = [
        'group' => 'group',
        'field' => 'field',
        'operator' => 'operator',
        'counterparty_id' => 'counterparty',
        'money_account_id' => 'moneyAccount',
        'value' => 'value',
        'value_to' => 'valueTo',
    ];

    private function __construct()
    {
    }

    /** @return array<string, mixed> */
    public static function fromRule(CashTransactionAutoRule $rule): array
    {
        return [
            'name' => $rule->getName(),
            'priority' => $rule->getPriority(),
            'mode' => $rule->getMode()->value,
            'action' => $rule->getAction()->value,
            'operation_type' => $rule->getOperationType()->value,
            'comparison_version' => $rule->getComparisonVersion()->value,
            'cashflow_category_id' => $rule->getCashflowCategory()?->getId(),
            'counterparty_id' => $rule->getCounterparty()?->getId(),
            'project_direction_id' => $rule->getProjectDirection()?->getId(),
            'responsibility_center_id' => $rule->getResponsibilityCenterId(),
            'conditions' => array_values(array_map(static fn (CashTransactionAutoRuleCondition $condition): array => [
                'group' => $condition->getGroup()->value,
                'field' => $condition->getField()->value,
                'operator' => $condition->getOperator()->value,
                'counterparty_id' => $condition->getCounterparty()?->getId(),
                'money_account_id' => $condition->getMoneyAccount()?->getId(),
                'value' => $condition->getValue(),
                'value_to' => $condition->getValueTo(),
            ], $rule->getConditions()->toArray())),
        ];
    }

    /**
     * Данные для `submit()` формы CashTransactionAutoRuleType. Неизвестные ключи отбрасываются;
     * типы и допустимые значения проверяет сама форма.
     *
     * @param array<mixed> $values
     *
     * @return array<string, mixed>
     */
    public static function toFormData(array $values): array
    {
        $data = self::map($values, self::FIELDS);
        $conditions = $values['conditions'] ?? [];
        $data['conditions'] = \is_array($conditions)
            ? array_map(static fn (mixed $condition): mixed => \is_array($condition) ? self::map($condition, self::CONDITION_FIELDS) : $condition, array_values($conditions))
            : $conditions;

        return $data;
    }

    /**
     * @param array<mixed> $values
     * @param array<string, string> $keys
     *
     * @return array<string, mixed>
     */
    private static function map(array $values, array $keys): array
    {
        $data = [];
        foreach ($keys as $from => $to) {
            $data[$to] = $values[$from] ?? null;
        }

        return $data;
    }
}

<?php

declare(strict_types=1);

namespace App\Cash\Http;

use App\Cash\Application\DTO\CashAutoRuleQualityCounts;
use App\Cash\Application\DTO\CashAutoRuleQualityPeriod;
use App\Cash\Application\Service\AutoRule\CashTransactionAutoRuleTargetValidator;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Enum\Transaction\CashAutoRuleQualityMetric;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField as Field;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionGroup as Group;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator as Operator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Cash\Infrastructure\Query\CashAutoRuleQualityQuery;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository;
use App\Company\Entity\Company;
use App\Company\Facade\FinancialResponsibilityCenterFacade;

/**
 * Список автоправил для HTML-страницы и JSON API: одни фильтры, показатели качества и подсказки строки.
 * Неверный период — CashAutoRuleFilterException (422); прочие неверные фильтры молча не применяются.
 */
final readonly class CashAutoRuleListPage
{
    public const PER_PAGE = 50;
    public const STATUS_ACTIVE = 'active';
    public const STATUS_DISABLED = 'disabled';
    public const STATUS_ALL = 'all';
    /** Колонки показателей в списке. */
    public const QUALITY_METRICS = [CashAutoRuleQualityMetric::ASSIGNED, CashAutoRuleQualityMetric::CORRECTED, CashAutoRuleQualityMetric::CONFLICTS];

    public function __construct(
        private CashAutoRuleQualityQuery $quality,
        private CashflowCategoryRepository $categoryRepo,
        private CashTransactionAutoRuleRepository $repo,
        private CashAutoRulePage $page,
        private FinancialResponsibilityCenterFacade $responsibilityCenters,
    ) {
    }

    public function build(
        Company $company,
        ?string $category = null,
        ?string $includeChildren = null,
        ?string $action = null,
        ?string $operationType = null,
        ?string $status = null,
        ?string $q = null,
        int $page = 1,
        string $from = '',
        string $to = '',
    ): CashAutoRuleListView {
        $companyId = (string) $company->getId();
        $period = CashAutoRuleQualityPeriod::fromStrings($from, $to);
        $categories = $this->categoryRepo->findTreeByCompany($company);
        $categoryFilter = null;
        if (null !== $category && '' !== $category) {
            foreach ($categories as $candidate) {
                if ($candidate->getId() === $category) {
                    $categoryFilter = $candidate;
                    break;
                }
            }
        }
        // «Включая вложенные» (выбрана группа в дереве фильтра): статья и все её потомки.
        $filterCategories = null === $categoryFilter ? [] : [$categoryFilter];
        if ([] !== $filterCategories && '1' === $includeChildren) {
            for ($i = 0; $i < \count($filterCategories); ++$i) {
                foreach ($categories as $candidate) {
                    if ($candidate->getParent() === $filterCategories[$i] && !\in_array($candidate, $filterCategories, true)) {
                        $filterCategories[] = $candidate;
                    }
                }
            }
        }
        // По умолчанию показываются только активные правила: отключённые — архив,
        // в рабочем списке они только шумят.
        $status = \in_array($status, [self::STATUS_ACTIVE, self::STATUS_DISABLED, self::STATUS_ALL], true) ? $status : self::STATUS_ACTIVE;
        $search = trim((string) $q);
        $pager = $this->repo->paginateByCompany(
            $company,
            null === $action || '' === $action ? null : CashTransactionAutoRuleAction::tryFrom($action),
            null === $operationType || '' === $operationType ? null : CashTransactionAutoRuleOperationType::tryFrom($operationType),
            $filterCategories,
            '' === $search ? null : $search,
            match ($status) {
                self::STATUS_ACTIVE => true,
                self::STATUS_DISABLED => false,
                default => null,
            },
            max(1, $page),
            self::PER_PAGE,
        );
        $items = iterator_to_array($pager->getCurrentPageResults(), false);
        $this->repo->loadListDetails($company, $items);

        $counts = $this->quality->summarize($companyId, array_map(static fn (CashTransactionAutoRule $rule): string => (string) $rule->getId(), $items), $period);
        $categoryIssues = [];
        $usage = [];
        $completeObservation = [] !== $items && $this->quality->hasCompleteEvaluationWindow($companyId, $period);
        foreach ($items as $item) {
            $id = (string) $item->getId();
            $categoryIssues[$id] = CashTransactionAutoRuleTargetValidator::categoryIssue($item);
            $counts[$id][$item->getRevision()] ??= new CashAutoRuleQualityCounts();
            krsort($counts[$id]);
            $current = $counts[$id][$item->getRevision()];
            if ($item->isActive() && $completeObservation && $item->getUpdatedAt() <= $period->from && 0 === $current->matched) {
                $usage[$id] = 'Нет совпадений среди обработанных операций';
            } elseif ($item->isActive() && $current->matched > 0 && 0 === $current->assigned) {
                $usage[$id] = 'Есть совпадения без назначений';
            }
        }

        return new CashAutoRuleListView(
            $pager,
            $items,
            $counts,
            $categoryIssues,
            $usage,
            $this->repo->countByCompany($company) > 0,
            $period,
            $this->quality->observedSince($companyId),
            array_flip($this->page->getResponsibilityCenterChoices($this->responsibilityCenters, $companyId)),
            array_values($categories),
            [
                'category' => $category, 'includeChildren' => $includeChildren, 'action' => $action, 'operationType' => $operationType,
                'status' => $status, 'q' => $search, 'from' => $period->from->format('Y-m-d'), 'to' => $period->to->format('Y-m-d'),
            ],
        );
    }

    /** @return list<array{value: string, label: string}> */
    public static function actionOptions(): array
    {
        return array_map(static fn (CashTransactionAutoRuleAction $action): array => ['value' => $action->value, 'label' => match ($action) {
            CashTransactionAutoRuleAction::FILL => 'Безопасно заполнить пустые поля',
            CashTransactionAutoRuleAction::UPDATE => 'Безопасно заполнить пустые поля (legacy UPDATE)',
        }], CashTransactionAutoRuleAction::cases());
    }

    /** @return list<array{value: string, label: string}> */
    public static function operationOptions(): array
    {
        return array_map(
            static fn (CashTransactionAutoRuleOperationType $type): array => ['value' => $type->value, 'label' => $type->label()],
            [CashTransactionAutoRuleOperationType::OUTFLOW, CashTransactionAutoRuleOperationType::INFLOW, CashTransactionAutoRuleOperationType::ANY],
        );
    }

    /** @return list<array{value: string, label: string}> */
    public static function statusOptions(): array
    {
        return [
            ['value' => self::STATUS_ACTIVE, 'label' => 'Активные'],
            ['value' => self::STATUS_DISABLED, 'label' => 'Отключённые'],
            ['value' => self::STATUS_ALL, 'label' => 'Все'],
        ];
    }

    /**
     * Условия строки списка: «[Группа. ]Поле оператор значение» через « · »; без условий у правила
     * «Любое» — «Без условий». Тип операции показывается отдельно (бейдж).
     */
    public static function conditionsText(CashTransactionAutoRule $rule): string
    {
        $parts = [];
        foreach ($rule->getConditions() as $condition) {
            $field = $condition->getField();
            $operator = $condition->getOperator();
            $value = match (true) {
                $operator->isValueless() => '',
                \in_array($field, [Field::COUNTERPARTY, Field::MERCHANT_COUNTERPARTY], true) => $condition->getCounterparty()?->getName() ?? '—',
                Field::MONEY_ACCOUNT === $field => $condition->getMoneyAccount()?->getName() ?? '—',
                Field::IS_TRANSFER === $field => 'true' === $condition->getValue() ? 'да' : 'нет',
                \in_array($field, [Field::DATE, Field::AMOUNT], true) => Operator::BETWEEN === $operator
                    ? self::conditionValue($field, $condition->getValue()).' до '.self::conditionValue($field, $condition->getValueTo())
                    : self::conditionValue($field, $condition->getValue()),
                default => '«'.$condition->getValue().'»',
            };
            $parts[] = rtrim((Group::REQUIRED === $condition->getGroup() ? '' : $condition->getGroup()->label().'. ')
                .$field->label().' '.(Field::INN === $field ? '=' : $operator->label()).' '.$value);
        }
        if ([] === $parts && CashTransactionAutoRuleOperationType::ANY === $rule->getOperationType()) {
            return 'Без условий';
        }

        return implode(' · ', $parts);
    }

    /**
     * ЦФО строки: метка действующего, «ЦФО недоступен или архивирован» для прочих, null — не задан.
     *
     * @param array<string, string> $labels
     */
    public static function centerLabel(?string $centerId, array $labels): ?string
    {
        if (null === $centerId || '' === $centerId) {
            return null;
        }

        return $labels[$centerId] ?? 'ЦФО недоступен или архивирован';
    }

    /** Даты хранятся как Y-m-d; показываются по-русски, нераспознанное — как есть. */
    private static function conditionValue(Field $field, ?string $value): string
    {
        if (Field::DATE === $field && null !== $value && 1 === preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if (false !== $date) {
                return $date->format('d.m.Y');
            }
        }

        return (string) $value;
    }
}

<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Application\DTO\CashAutoRuleQualityCounts;
use App\Cash\Application\DTO\CashAutoRuleQualityPeriod;
use App\Cash\Application\Service\AutoRule\CashTransactionAutoRuleTargetValidator;
use App\Cash\Application\Service\Category\CashflowCategoryTreeBuilder;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Enum\Transaction\CashAutoRuleQualityMetric;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Cash\Infrastructure\Query\CashAutoRuleQualityQuery;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository;
use App\Company\Facade\FinancialResponsibilityCenterFacade;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/cash-transaction-auto-rules')]
final class CashAutoRuleIndexController extends AbstractController
{
    private const LIST_PER_PAGE = 50;
    private const STATUS_ACTIVE = 'active';
    private const STATUS_DISABLED = 'disabled';
    private const STATUS_ALL = 'all';

    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashAutoRuleQualityQuery $quality,
        private readonly CashflowCategoryRepository $categoryRepo,
        private readonly CashTransactionAutoRuleRepository $repo,
        private readonly \App\Cash\Http\CashAutoRulePage $page,
        private readonly FinancialResponsibilityCenterFacade $responsibilityCenterFacade,
        private readonly CashflowCategoryTreeBuilder $treeBuilder,
    ) {
    }

    #[Route('/', name: 'cash_transaction_auto_rule_index', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $company = $this->companyService->getActiveCompany();
        $companyId = (string) $company->getId();
        $categories = $this->categoryRepo->findTreeByCompany($company);
        $actionValue = $request->query->get('action');
        $operationTypeValue = $request->query->get('operationType');
        $categoryValue = $request->query->get('category');
        $actionFilter = $actionValue ? CashTransactionAutoRuleAction::tryFrom($actionValue) : null;
        $operationTypeFilter = $operationTypeValue ? CashTransactionAutoRuleOperationType::tryFrom($operationTypeValue) : null;
        $categoryFilter = null;
        if ($categoryValue) {
            foreach ($categories as $category) {
                if ($category->getId() === $categoryValue) {
                    $categoryFilter = $category;
                    break;
                }
            }
        }
        // «Включая вложенные» (выбрана группа в дереве фильтра): статья и все её потомки.
        $filterCategories = null === $categoryFilter ? [] : [$categoryFilter];
        if ([] !== $filterCategories && '1' === $request->query->get('includeChildren')) {
            for ($i = 0; $i < \count($filterCategories); ++$i) {
                foreach ($categories as $category) {
                    if ($category->getParent() === $filterCategories[$i] && !\in_array($category, $filterCategories, true)) {
                        $filterCategories[] = $category;
                    }
                }
            }
        }
        // По умолчанию показываются только активные правила: отключённые — архив,
        // в рабочем списке они только шумят.
        $statusValue = (string) $request->query->get('status', self::STATUS_ACTIVE);
        if (!in_array($statusValue, [self::STATUS_ACTIVE, self::STATUS_DISABLED, self::STATUS_ALL], true)) {
            $statusValue = self::STATUS_ACTIVE;
        }
        $isActiveFilter = match ($statusValue) {
            self::STATUS_ACTIVE => true,
            self::STATUS_DISABLED => false,
            default => null,
        };
        $searchValue = trim((string) $request->query->get('q', ''));
        $pager = $this->repo->paginateByCompany($company, $actionFilter, $operationTypeFilter, $filterCategories, '' === $searchValue ? null : $searchValue, $isActiveFilter, max(1, (int) $request->query->get('page', 1)), self::LIST_PER_PAGE);
        $items = iterator_to_array($pager->getCurrentPageResults());
        $this->repo->loadListDetails($company, $items);
        $period = CashAutoRuleQualityPeriod::fromStrings($request->query->getString('from'), $request->query->getString('to'));
        $ruleIds = array_map(static fn (CashTransactionAutoRule $rule): string => (string) $rule->getId(), $items);
        $counts = $this->quality->summarize($companyId, array_values($ruleIds), $period);
        $categoryIssues = [];
        $usage = [];
        $completeObservation = [] !== $items && $this->quality->hasCompleteEvaluationWindow($companyId, $period);
        foreach ($items as $item) {
            $categoryIssues[$item->getId()] = CashTransactionAutoRuleTargetValidator::categoryIssue($item);
            $counts[$item->getId()][$item->getRevision()] ??= new CashAutoRuleQualityCounts();
            krsort($counts[$item->getId()]);
            $currentCounts = $counts[$item->getId()][$item->getRevision()];
            if ($item->isActive() && $completeObservation && $item->getUpdatedAt() <= $period->from && 0 === $currentCounts->matched) {
                $usage[$item->getId()] = 'Нет совпадений среди обработанных операций';
            } elseif ($item->isActive() && $currentCounts->matched > 0 && 0 === $currentCounts->assigned) {
                $usage[$item->getId()] = 'Есть совпадения без назначений';
            }
        }
        $hasAnyRule = $this->repo->countByCompany($company) > 0;
        $actionOptions = array_map(static fn (CashTransactionAutoRuleAction $action) => ['value' => $action->value, 'label' => match ($action) {
            CashTransactionAutoRuleAction::FILL => 'Безопасно заполнить пустые поля',
            CashTransactionAutoRuleAction::UPDATE => 'Безопасно заполнить пустые поля (legacy UPDATE)',
        }], CashTransactionAutoRuleAction::cases());
        $operationOptions = array_map(static fn (CashTransactionAutoRuleOperationType $type) => ['value' => $type->value, 'label' => $type->label()], [CashTransactionAutoRuleOperationType::OUTFLOW, CashTransactionAutoRuleOperationType::INFLOW, CashTransactionAutoRuleOperationType::ANY]);

        return $this->render('cash_transaction_auto_rule/index.html.twig', [
            'items' => $items,
            'categoryIssues' => $categoryIssues,
            'qualityCounts' => $counts,
            'ruleUsage' => $usage,
            'qualityPeriod' => $period,
            'qualityMetrics' => [CashAutoRuleQualityMetric::ASSIGNED, CashAutoRuleQualityMetric::CORRECTED, CashAutoRuleQualityMetric::CONFLICTS],
            'observedSince' => $this->quality->observedSince($companyId),
            'pager' => $pager,
            'hasAnyRule' => $hasAnyRule,
            'categories' => $categories,
            'actionOptions' => $actionOptions,
            'operationOptions' => $operationOptions,
            'categoryTree' => $this->treeBuilder->build($categories),
            'statusOptions' => [
                ['value' => self::STATUS_ACTIVE, 'label' => 'Активные'],
                ['value' => self::STATUS_DISABLED, 'label' => 'Отключённые'],
                ['value' => self::STATUS_ALL, 'label' => 'Все'],
            ],
            'responsibilityCenterLabels' => array_flip($this->page->getResponsibilityCenterChoices($this->responsibilityCenterFacade, $companyId)),
            'filters' => [
                'category' => $categoryValue, 'includeChildren' => $request->query->get('includeChildren'), 'action' => $actionValue, 'operationType' => $operationTypeValue,
                'status' => $statusValue, 'q' => $searchValue, 'from' => $period->from->format('Y-m-d'), 'to' => $period->to->format('Y-m-d'),
            ],
        ]);
    }
}

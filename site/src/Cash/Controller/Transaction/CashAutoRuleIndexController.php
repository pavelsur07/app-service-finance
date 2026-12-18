<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Application\Service\Category\CashflowCategoryTreeBuilder;
use App\Cash\Http\CashAutoRuleListPage;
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
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashAutoRuleListPage $listPage,
        private readonly CashflowCategoryTreeBuilder $treeBuilder,
    ) {
    }

    #[Route('/', name: 'cash_transaction_auto_rule_index', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $query = $request->query;
        $list = $this->listPage->build(
            $this->companyService->getActiveCompany(),
            category: self::stringOrNull($query->get('category')),
            includeChildren: self::stringOrNull($query->get('includeChildren')),
            action: self::stringOrNull($query->get('action')),
            operationType: self::stringOrNull($query->get('operationType')),
            status: self::stringOrNull($query->get('status')),
            q: self::stringOrNull($query->get('q')),
            page: (int) $query->get('page', 1),
            from: $query->getString('from'),
            to: $query->getString('to'),
        );

        return $this->render('cash_transaction_auto_rule/index.html.twig', [
            'items' => $list->items,
            'categoryIssues' => $list->categoryIssues,
            'qualityCounts' => $list->counts,
            'ruleUsage' => $list->usage,
            'qualityPeriod' => $list->period,
            'qualityMetrics' => CashAutoRuleListPage::QUALITY_METRICS,
            'observedSince' => $list->observedSince,
            'pager' => $list->pager,
            'hasAnyRule' => $list->hasAnyRule,
            'categories' => $list->categories,
            'actionOptions' => CashAutoRuleListPage::actionOptions(),
            'operationOptions' => CashAutoRuleListPage::operationOptions(),
            'categoryTree' => $this->treeBuilder->build($list->categories),
            'statusOptions' => CashAutoRuleListPage::statusOptions(),
            'responsibilityCenterLabels' => $list->centerLabels,
            'filters' => $list->filters,
        ]);
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return null === $value ? null : (string) $value;
    }
}

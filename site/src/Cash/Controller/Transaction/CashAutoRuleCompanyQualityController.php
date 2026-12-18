<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Application\DTO\CashAutoRuleQualityPeriod;
use App\Cash\Enum\Transaction\CashAutoRuleCoverageMetric;
use App\Cash\Http\CashAutoRuleQualityPage;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
final class CashAutoRuleCompanyQualityController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companies,
        private readonly CashAutoRuleQualityPage $qualityPage,
    ) {
    }

    #[Route('/cash-transaction-auto-rules/quality', name: 'cash_transaction_auto_rule_company_quality', methods: ['GET'])]
    #[Route('/cash-transaction-auto-rules/quality/operations/{metric}', name: 'cash_transaction_auto_rule_coverage_operations', requirements: ['metric' => 'eligible|covered|unattributed|observed|no_match|category_conflict'], methods: ['GET'])]
    public function __invoke(Request $request, ?CashAutoRuleCoverageMetric $metric = null): Response
    {
        $companyId = (string) $this->companies->getActiveCompany()->getId();
        $from = $request->query->getString('from');
        $to = $request->query->getString('to');
        if (null === $metric) {
            $view = $this->qualityPage->company($companyId, $from, $to);

            return $this->render('cash_transaction_auto_rule/company_quality.html.twig', [
                'period' => $view->period,
                'coverage' => $view->coverage,
                'observed' => $view->observed,
                'noMatch' => $view->noMatch,
                'categoryConflict' => $view->categoryConflict,
                'observedSince' => $view->observedSince,
            ]);
        }

        $period = CashAutoRuleQualityPeriod::fromStrings($from, $to);
        $currency = $request->query->getString('currency');
        $direction = $request->query->getString('direction');

        return $this->render('cash_transaction_auto_rule/coverage_operations.html.twig', [
            'metric' => $metric, 'period' => $period, 'currency' => $currency, 'direction' => $direction,
            'pager' => $this->qualityPage->coverageOperations($companyId, $metric, $period, $currency, $direction, $request->query->getInt('page', 1)),
        ]);
    }
}

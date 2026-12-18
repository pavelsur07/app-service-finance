<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Enum\Transaction\CashAutoRuleCoverageMetric;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Качество автоправил компании и операции покрытия — оболочки острова (страницы `company-quality` и `coverage`). */
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
final class CashAutoRuleCompanyQualityController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companies,
    ) {
    }

    #[Route('/cash-transaction-auto-rules/quality', name: 'cash_transaction_auto_rule_company_quality', methods: ['GET'])]
    #[Route('/cash-transaction-auto-rules/quality/operations/{metric}', name: 'cash_transaction_auto_rule_coverage_operations', requirements: ['metric' => 'eligible|covered|unattributed|observed|no_match|category_conflict'], methods: ['GET'])]
    public function __invoke(?CashAutoRuleCoverageMetric $metric = null): Response
    {
        $this->companies->getActiveCompany();

        return $this->render('cash_transaction_auto_rule/island.html.twig', null === $metric
            ? ['page' => 'company-quality', 'title' => 'Качество автоправил ДДС', 'props' => []]
            : ['page' => 'coverage', 'title' => $metric->label(), 'props' => ['metric' => $metric->value]]);
    }
}

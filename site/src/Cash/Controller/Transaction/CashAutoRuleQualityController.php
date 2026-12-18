<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Enum\Transaction\CashAutoRuleQualityMetric;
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
final class CashAutoRuleQualityController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companies,
        private readonly CashAutoRuleQualityPage $qualityPage,
    ) {
    }

    #[Route('/cash-transaction-auto-rules/{id}/quality/{revision}/{metric}', name: 'cash_transaction_auto_rule_quality', requirements: ['id' => '[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}', 'revision' => '[1-9]\d*', 'metric' => 'assigned|corrected|conflicts|confirmed|unknown|matched'], methods: ['GET'])]
    public function __invoke(Request $request, string $id, int $revision, CashAutoRuleQualityMetric $metric): Response
    {
        $view = $this->qualityPage->revision(
            (string) $this->companies->getActiveCompany()->getId(), $id, $revision, $metric,
            $request->query->getString('from'), $request->query->getString('to'), $request->query->getInt('page', 1),
        );

        return $this->render('cash_transaction_auto_rule/quality.html.twig', [
            'rule' => $view->rule, 'revision' => $view->revision, 'metric' => $view->metric, 'period' => $view->period,
            'canSearchExclusion' => $view->canSearchExclusion,
            'metrics' => CashAutoRuleQualityMetric::cases(),
            'counts' => $view->counts,
            'observedSince' => $view->observedSince,
            'pager' => $view->pager,
        ]);
    }
}

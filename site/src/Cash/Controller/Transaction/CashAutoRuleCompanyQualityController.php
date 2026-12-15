<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Application\DTO\CashAutoRuleQualityPeriod;
use App\Cash\Enum\Transaction\CashAutoRuleCoverageMetric;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Infrastructure\Query\CashAutoRuleQualityQuery;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
final class CashAutoRuleCompanyQualityController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companies,
        private readonly CashAutoRuleQualityQuery $quality,
    ) {
    }

    #[Route('/cash-transaction-auto-rules/quality', name: 'cash_transaction_auto_rule_company_quality', methods: ['GET'])]
    #[Route('/cash-transaction-auto-rules/quality/operations/{metric}', name: 'cash_transaction_auto_rule_coverage_operations', requirements: ['metric' => 'eligible|covered|unattributed|observed|no_match|category_conflict'], methods: ['GET'])]
    public function __invoke(Request $request, ?CashAutoRuleCoverageMetric $metric = null): Response
    {
        $companyId = (string) $this->companies->getActiveCompany()->getId();
        $period = CashAutoRuleQualityPeriod::fromStrings($request->query->getString('from'), $request->query->getString('to'));
        $observedSince = $this->quality->evaluationObservedSince($companyId);
        if (null === $metric) {
            $coverage = $this->quality->coverage($companyId, $period);

            return $this->render('cash_transaction_auto_rule/company_quality.html.twig', [
                'period' => $period,
                'coverage' => $coverage,
                'observed' => array_sum(array_column($coverage, 'observed')),
                'noMatch' => array_sum(array_column($coverage, 'noMatch')),
                'categoryConflict' => array_sum(array_column($coverage, 'categoryConflict')),
                'observedSince' => $observedSince,
            ]);
        }

        $currency = $request->query->getString('currency');
        $directionValue = $request->query->getString('direction');
        $direction = CashDirection::tryFrom($directionValue);
        if (('' !== $currency && !preg_match('/^[A-Z]{3}$/D', $currency)) || ('' !== $directionValue && null === $direction)) {
            throw new UnprocessableEntityHttpException('Укажите валюту и направление из отчёта.');
        }

        return $this->render('cash_transaction_auto_rule/coverage_operations.html.twig', [
            'metric' => $metric, 'period' => $period, 'currency' => $currency, 'direction' => $directionValue,
            'observedSince' => $observedSince,
            'pager' => $this->quality->coverageOperations(
                $companyId, $period, $metric, max(1, $request->query->getInt('page', 1)),
                '' === $currency ? null : $currency, $direction,
            ),
        ]);
    }
}

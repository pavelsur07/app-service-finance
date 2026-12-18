<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Application\Service\AutoRule\CashRuleHistoryCandidates;
use App\Cash\Http\CashRuleCandidatesPage;
use App\Cash\Infrastructure\Query\CashCategorizationQuery;
use App\Cash\Infrastructure\Query\CashTransactionAutoRuleCandidateQuery;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route(
    '/cash-transaction-auto-rules/candidates',
    name: 'cash_transaction_auto_rule_candidates',
    methods: ['GET'],
)]
final class CashTransactionAutoRuleCandidateController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompanyService,
        private readonly CashRuleCandidatesPage $candidatesPage,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $view = $this->candidatesPage->build(
            (string) $this->activeCompanyService->getActiveCompany()->getId(),
            $request->query->getString('search'),
            $request->query->getString('rule'),
        );

        return $this->render('cash_transaction_auto_rule/candidates.html.twig', [
            'companyId' => $view->companyId,
            'phraseAvailable' => $view->phraseAvailable,
            'refinement' => $view->refinement,
            'phraseTargets' => $view->phraseTargets,
            'phraseSearches' => $view->phraseSearches,
            'dismissedCandidates' => $view->dismissed,
            'phraseReview' => $view->phraseReview, 'selectedSearch' => $view->selectedSearch,
            'candidates' => $view->candidates, 'strictTruncated' => $view->strictTruncated,
            'verifiedCandidates' => $view->verified->candidates, 'verifiedTruncated' => $view->verified->truncated,
            'verifiedLimit' => $view->verified->limitExceeded ? CashRuleHistoryCandidates::HISTORY_LIMIT : null,
            'phraseDismissed' => $view->phraseDismissed,
            'aiProposals' => $view->aiProposals, 'aiTruncated' => $view->aiTruncated,
            'aiProposalMinConfirmed' => CashCategorizationQuery::RULE_PROPOSAL_MIN_CONFIRMED,
            'dateFrom' => $view->dateFrom,
            'dateTo' => $view->dateTo,
            'minSamples' => CashTransactionAutoRuleCandidateQuery::MIN_SAMPLES,
            'minDistinctDates' => CashTransactionAutoRuleCandidateQuery::MIN_DISTINCT_DATES,
            'maxCandidates' => CashTransactionAutoRuleCandidateQuery::MAX_CANDIDATES,
        ]);
    }
}

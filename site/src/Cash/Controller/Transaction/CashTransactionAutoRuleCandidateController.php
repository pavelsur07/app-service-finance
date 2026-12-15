<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Application\DTO\CashRulePhraseWindow;
use App\Cash\Application\Service\AutoRule\CashRuleCandidateCatalog;
use App\Cash\Application\Service\AutoRule\CashRuleHistoryCandidates;
use App\Cash\Application\Service\AutoRule\CashRulePhraseRefinement;
use App\Cash\Infrastructure\Query\CashCategorizationQuery;
use App\Cash\Infrastructure\Query\CashRuleCandidateDismissals;
use App\Cash\Infrastructure\Query\CashRulePhraseQuery;
use App\Cash\Infrastructure\Query\CashTransactionAutoRuleCandidateQuery;
use App\Company\Security\ModuleAccess;
use App\ServiceGateway\Facade\AiTaskFacadeInterface;
use App\Shared\Service\ActiveCompanyService;
use Ramsey\Uuid\Uuid;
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
        private readonly CashTransactionAutoRuleCandidateQuery $candidateQuery,
        private readonly AiTaskFacadeInterface $gateway,
        private readonly CashRulePhraseQuery $phrases,
        private readonly CashRuleCandidateCatalog $catalog,
        private readonly CashRuleCandidateDismissals $dismissals,
        private readonly CashRulePhraseRefinement $refinement,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $today = new \DateTimeImmutable('today');
        $from = $today->modify(sprintf('-%d days', CashTransactionAutoRuleCandidateQuery::PERIOD_DAYS));
        $companyId = (string) $this->activeCompanyService->getActiveCompany()->getId();

        $budget = $this->gateway->isEnabledForCompany($companyId) ? $this->gateway->budgetFor($companyId) : null;
        $available = null !== $budget && !$budget->exceeded();
        $task = $request->query->getString('search');
        $review = '' !== $task && Uuid::isValid($task) ? $this->phrases->review($companyId, $task) : null;
        if ('' !== $task && null === $review) {
            throw $this->createNotFoundException();
        }

        $source = $request->query->getString('rule');
        $refinement = '' !== $source && Uuid::isValid($source) ? $this->refinement->resolve($companyId, $source) : null;
        if ('' !== $source && null === $refinement) {
            throw $this->createNotFoundException();
        }

        $dismissed = $this->dismissals->keys($companyId);
        [$history, $historyTruncated] = $this->catalog->strict($companyId, $today, $dismissed);
        [$aiProposals, $aiTruncated] = $this->catalog->ai($companyId, $dismissed);
        $verified = $this->catalog->verified($companyId, $today, $dismissed);
        $phraseKey = $review?->candidate?->key();

        return $this->render('cash_transaction_auto_rule/candidates.html.twig', [
            'companyId' => $companyId,
            'phraseAvailable' => $available,
            'refinement' => $refinement,
            'phraseTargets' => $available ? $this->candidateQuery->phraseTargets($companyId, CashRulePhraseWindow::forBudget($today, min($budget->lookbackDays, CashTransactionAutoRuleCandidateQuery::PERIOD_DAYS))) : [],
            'phraseSearches' => $this->phrases->searches($companyId),
            'dismissedCandidates' => $dismissed,
            'phraseReview' => $review, 'selectedSearch' => $task,
            'candidates' => $history, 'strictTruncated' => $historyTruncated,
            'verifiedCandidates' => $verified->candidates, 'verifiedTruncated' => $verified->truncated,
            'verifiedLimit' => $verified->limitExceeded ? CashRuleHistoryCandidates::HISTORY_LIMIT : null,
            'phraseDismissed' => null !== $phraseKey && isset($dismissed[$phraseKey]),
            'aiProposals' => $aiProposals, 'aiTruncated' => $aiTruncated,
            'aiProposalMinConfirmed' => CashCategorizationQuery::RULE_PROPOSAL_MIN_CONFIRMED,
            'dateFrom' => $from,
            'dateTo' => $today,
            'minSamples' => CashTransactionAutoRuleCandidateQuery::MIN_SAMPLES,
            'minDistinctDates' => CashTransactionAutoRuleCandidateQuery::MIN_DISTINCT_DATES,
            'maxCandidates' => CashTransactionAutoRuleCandidateQuery::MAX_CANDIDATES,
        ]);
    }
}

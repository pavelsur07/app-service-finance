<?php

declare(strict_types=1);

namespace App\Cash\Http;

use App\Cash\Application\DTO\CashRulePhraseWindow;
use App\Cash\Application\Service\AutoRule\CashRuleCandidateCatalog;
use App\Cash\Application\Service\AutoRule\CashRulePhraseRefinement;
use App\Cash\Exception\CashAutoRuleNotFoundException;
use App\Cash\Infrastructure\Query\CashRuleCandidateDismissals;
use App\Cash\Infrastructure\Query\CashRulePhraseQuery;
use App\Cash\Infrastructure\Query\CashTransactionAutoRuleCandidateQuery;
use App\ServiceGateway\Facade\AiTaskFacadeInterface;
use Ramsey\Uuid\Uuid;

/**
 * Кандидаты автоправил для HTML-страницы и JSON API.
 * Непустой `search` или `rule`, который не найден у компании, — 404.
 */
final readonly class CashRuleCandidatesPage
{
    public function __construct(
        private CashTransactionAutoRuleCandidateQuery $candidateQuery,
        private AiTaskFacadeInterface $gateway,
        private CashRulePhraseQuery $phrases,
        private CashRuleCandidateCatalog $catalog,
        private CashRuleCandidateDismissals $dismissals,
        private CashRulePhraseRefinement $refinement,
    ) {
    }

    public function build(string $companyId, string $search, string $rule): CashRuleCandidatesView
    {
        $today = new \DateTimeImmutable('today');
        $budget = $this->gateway->isEnabledForCompany($companyId) ? $this->gateway->budgetFor($companyId) : null;
        $available = null !== $budget && !$budget->exceeded();
        $review = '' !== $search && Uuid::isValid($search) ? $this->phrases->review($companyId, $search) : null;
        if ('' !== $search && null === $review) {
            throw new CashAutoRuleNotFoundException();
        }
        $refinement = '' !== $rule && Uuid::isValid($rule) ? $this->refinement->resolve($companyId, $rule) : null;
        if ('' !== $rule && null === $refinement) {
            throw new CashAutoRuleNotFoundException();
        }

        $dismissed = $this->dismissals->keys($companyId);
        [$strict, $strictTruncated] = $this->catalog->strict($companyId, $today, $dismissed);
        [$aiProposals, $aiTruncated] = $this->catalog->ai($companyId, $dismissed);
        $phraseKey = $review?->candidate?->key();

        return new CashRuleCandidatesView(
            $companyId,
            $available,
            $refinement,
            null !== $budget && $available
                ? $this->candidateQuery->phraseTargets($companyId, CashRulePhraseWindow::forBudget($today, min($budget->lookbackDays, CashTransactionAutoRuleCandidateQuery::PERIOD_DAYS)))
                : [],
            $this->phrases->searches($companyId),
            $dismissed,
            $review,
            $search,
            null !== $phraseKey && isset($dismissed[$phraseKey]),
            $strict,
            $strictTruncated,
            $this->catalog->verified($companyId, $today, $dismissed),
            $aiProposals,
            $aiTruncated,
            $today->modify(\sprintf('-%d days', CashTransactionAutoRuleCandidateQuery::PERIOD_DAYS)),
            $today,
        );
    }
}

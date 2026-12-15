<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Application\DTO\CashAiRuleProposal;
use App\Cash\Application\Service\AutoRule\CashRuleCandidateCatalog;
use App\Cash\Application\Service\AutoRule\CashRuleCandidateDraft;
use App\Cash\Infrastructure\Query\CashRuleCandidateDismissals;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_WRITE)]
final class CashAutoRuleCandidateDismissController extends AbstractController
{
    #[Route('/cash-transaction-auto-rules/candidates/dismiss', name: 'cash_transaction_auto_rule_candidate_dismiss', methods: ['POST'])]
    public function __invoke(
        Request $request,
        ActiveCompanyService $activeCompany,
        AuditContextProvider $actor,
        CashRuleCandidateDraft $candidates,
        CashRuleCandidateCatalog $catalog,
        CashRuleCandidateDismissals $dismissals,
    ): Response {
        $companyId = (string) $activeCompany->getActiveCompany()->getId();
        $key = $request->request->getString('key');
        if (!$this->isCsrfTokenValid('cash_rule_candidate_dismiss_'.$companyId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if (1 !== preg_match('/^[0-9a-f]{64}$/D', $key)) {
            throw $this->createNotFoundException();
        }

        $dismissed = $dismissals->keys($companyId);
        if (!isset($dismissed[$key])) {
            $source = $request->request->getString('search');
            $candidate = $candidates->find($companyId, '' === $source ? $key : $source);
            if ($candidate?->key() !== $key && !('' === $source && array_any(
                $catalog->ai($companyId, $dismissed)[0],
                static fn (CashAiRuleProposal $proposal): bool => $proposal->key() === $key,
            ))) {
                throw $this->createNotFoundException();
            }
            $dismissals->dismiss($companyId, $key, (string) $actor->getActorUserId());
        }
        $this->addFlash('success', 'Кандидат отклонён.');

        return $this->redirectToRoute('cash_transaction_auto_rule_candidates', status: Response::HTTP_SEE_OTHER);
    }
}

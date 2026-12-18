<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Application\AutoRule\DismissCashRuleCandidateAction;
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
        DismissCashRuleCandidateAction $dismiss,
    ): Response {
        $companyId = (string) $activeCompany->getActiveCompany()->getId();
        if (!$this->isCsrfTokenValid('cash_rule_candidate_dismiss_'.$companyId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if (!$dismiss($companyId, $request->request->getString('key'), $request->request->getString('search'), (string) $actor->getActorUserId())) {
            throw $this->createNotFoundException();
        }
        $this->addFlash('success', 'Кандидат отклонён.');

        return $this->redirectToRoute('cash_transaction_auto_rule_candidates', status: Response::HTTP_SEE_OTHER);
    }
}

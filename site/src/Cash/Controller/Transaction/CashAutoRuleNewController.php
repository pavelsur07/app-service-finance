<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Application\AutoRule\SaveCashTransactionAutoRuleAction;
use App\Cash\Http\CashAutoRulePage;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/cash-transaction-auto-rules')]
final class CashAutoRuleNewController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly SaveCashTransactionAutoRuleAction $save,
        private readonly AuditContextProvider $auditContextProvider,
        private readonly CashAutoRulePage $page,
    ) {
    }

    #[Route('/new', name: 'cash_transaction_auto_rule_new', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
    {
        $company = $this->companyService->getActiveCompany();
        if ($request->isMethod('POST')) {
            $this->denyAccessUnlessGranted(ModuleAccess::FINANCE_WRITE);
        }
        $companyId = (string) $company->getId();
        $categories = $this->page->categoryTree($company);
        $actorId = $this->auditContextProvider->getActorUserId();
        $confirming = 'confirm' === $request->request->get('intent');
        $submittedId = $request->request->getString('draftId');
        $rule = $this->save->createDraft($company, $actorId, $confirming && Uuid::isValid($submittedId) ? $submittedId : null);
        // Операция-источник нужна и при повторном рендере после невалидного POST:
        // именно тогда пользователь правит условие и смотрит на назначение платежа.
        $sourceTransaction = null;
        $candidateKey = $request->query->getString('candidate');
        if ('' !== $candidateKey && $request->isMethod('GET')) {
            $this->denyAccessUnlessGranted(ModuleAccess::FINANCE_READ);
            $this->page->fillFromCandidate($rule, $candidateKey, $categories);
        }
        $fromTransactionId = trim((string) $request->query->get('fromTransaction', ''));
        if ('' !== $fromTransactionId) {
            $this->denyAccessUnlessGranted(ModuleAccess::FINANCE_READ);
            $sourceTransaction = $this->page->sourceTransaction($companyId, $fromTransactionId);
            if ($request->isMethod('GET')) {
                $this->page->prefill($rule, $sourceTransaction, $categories);
            }
        }
        $form = $this->page->createForm($rule, $categories, null);
        $form->handleRequest($request);
        $this->page->validatePairTarget($form, null, null, $rule);
        $result = $this->page->processForm($form, $rule, null, $actorId, $confirming ? $request->request->getString('confirmation') : null);
        if ($result['saved']) {
            return $this->redirectToRoute('cash_transaction_auto_rule_index');
        }

        return $this->render('cash_transaction_auto_rule/new.html.twig', $result + ['draftId' => $rule->getId(), 'form' => $form->createView(), 'sourceTransaction' => $sourceTransaction]);
    }
}

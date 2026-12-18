<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Http\CashAutoRulePage;
use App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/cash-transaction-auto-rules')]
final class CashAutoRuleEditController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionAutoRuleRepository $repo,
        private readonly CashAutoRulePage $page,
        private readonly AuditContextProvider $auditContextProvider,
    ) {
    }

    #[Route('/{id}/edit', name: 'cash_transaction_auto_rule_edit', methods: ['GET', 'POST'])]
    public function __invoke(string $id, Request $request): Response
    {
        $company = $this->companyService->getActiveCompany();
        if ($request->isMethod('POST')) {
            $this->denyAccessUnlessGranted(ModuleAccess::FINANCE_WRITE);
        }
        $original = $this->repo->findOneByIdAndCompanyId($id, (string) $company->getId());
        if (!$original) {
            throw $this->createNotFoundException();
        }
        $actorId = $this->auditContextProvider->getActorUserId();
        $rule = $this->page->draftForEdit($original, $actorId);
        $confirming = $request->isMethod('POST') && 'confirm' === $request->request->getString('intent');
        $search = $request->query->getString('exclusion');
        if ('' !== $search) {
            $this->denyAccessUnlessGranted(ModuleAccess::FINANCE_READ);
            // Signed confirmation checks the revision and recognises already saved submissions.
            if (!$confirming) {
                $this->page->addExclusion($rule, $search);
            }
        }
        $currentProjectDirectionId = $rule->getProjectDirection()?->getId();
        $currentResponsibilityCenterId = $rule->getResponsibilityCenterId();
        $form = $this->page->createForm($rule, $this->page->categoryTree($company), $currentResponsibilityCenterId, [
            'action' => '' === $search ? '' : $this->generateUrl('cash_transaction_auto_rule_edit', ['id' => $id, 'exclusion' => $search]),
        ]);
        $form->handleRequest($request);
        $this->page->validatePairTarget($form, $currentProjectDirectionId, $currentResponsibilityCenterId, $rule);
        $result = $this->page->processForm($form, $rule, $original, $actorId, $confirming ? $request->request->getString('confirmation') : null);
        if ($result['saved']) {
            return $this->redirectToRoute('cash_transaction_auto_rule_index');
        }

        return $this->render('cash_transaction_auto_rule/edit.html.twig', $result + ['draftId' => $rule->getId(), 'form' => $form->createView(), 'item' => $rule]);
    }
}

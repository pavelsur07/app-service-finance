<?php

declare(strict_types=1);

namespace App\Cash\Controller\Accounts;

use App\Cash\Application\Accounts\SaveMoneyAccountAction;
use App\Cash\Form\Accounts\MoneyAccountType as MoneyAccountFormType;
use App\Cash\Repository\Accounts\MoneyAccountRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/accounts')]
final class MoneyAccountEditController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompanyService,
        private readonly MoneyAccountRepository $accountRepository,
        private readonly SaveMoneyAccountAction $saveMoneyAccount,
    ) {
    }

    #[Route('/{id}/edit', name: 'money_account_edit', requirements: ['id' => Requirement::UUID], methods: ['GET', 'POST'])]
    public function __invoke(Request $request, string $id): Response
    {
        $company = $this->activeCompanyService->getActiveCompany();
        if ($request->isMethod('POST')) {
            $this->denyAccessUnlessGranted(ModuleAccess::FINANCE_WRITE);
        }
        $account = $this->accountRepository->findOneByIdAndCompanyId($id, (string) $company->getId()) ?? throw $this->createNotFoundException();
        $form = $this->createForm(MoneyAccountFormType::class, $account, ['expanded_type' => true, 'currency_choices' => true, 'currency_disabled' => true]);
        foreach (['minimumSafeBalance', 'bankName', 'iban', 'bic', 'corrAccount', 'location', 'responsiblePerson', 'provider', 'walletId'] as $field) {
            $form->remove($field);
        }
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            ($this->saveMoneyAccount)($account);

            return $this->redirectToRoute('money_account_index');
        }

        return $this->render('profile/money_account/edit.html.twig', ['form' => $form->createView(), 'account' => $account]);
    }
}

<?php

declare(strict_types=1);

namespace App\OneC\Controller;

use App\Company\Entity\User;
use App\Company\Security\ModuleAccess;
use App\OneC\Application\SetBankAccountLinkAction;
use App\OneC\Exception\ConnectionNotFoundException;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class SetBankAccountLinkController extends AbstractController
{
    #[Route('/onec/connections/{id}/bank-accounts/{guid}/link', name: 'onec_bank_account_link', requirements: ['id' => Requirement::UUID, 'guid' => Requirement::UUID], methods: ['POST'])]
    #[IsGranted(ModuleAccess::FINANCE_WRITE)]
    public function __invoke(string $id, string $guid, Request $request, #[CurrentUser] User $user, ActiveCompanyService $activeCompany, SetBankAccountLinkAction $setLink): Response
    {
        if (!$this->isCsrfTokenValid('onec_link_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if (!$request->request->has('money_account_id')) {
            throw $this->createNotFoundException();
        }
        $target = $request->request->getString('money_account_id');
        try {
            $setLink($id, (string) $activeCompany->getActiveCompany()->getId(), $guid, '' === $target ? null : $target, (string) $user->getId());
        } catch (\DomainException $e) {
            $this->addFlash('danger', $e->getMessage());
        } catch (ConnectionNotFoundException) {
            throw $this->createNotFoundException();
        }

        return $this->redirectToRoute('onec_connection_card', ['id' => $id]);
    }
}

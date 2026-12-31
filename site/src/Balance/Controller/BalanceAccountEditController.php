<?php

declare(strict_types=1);

namespace App\Balance\Controller;

use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Адреса формы счёта: сама форма — окно на странице «Счета учёта». */
#[IsGranted('ROLE_USER')]
final class BalanceAccountEditController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly LedgerQuery $query,
    ) {
    }

    #[Route('/balance/accounts/new', name: 'balance_account_new', methods: ['GET'])]
    #[Route('/balance/accounts/{id}/edit', name: 'balance_account_edit', methods: ['GET'])]
    public function __invoke(?string $id = null): Response
    {
        $companyId = $this->activeCompany->getActiveCompany()->getId();
        if (null === $companyId) {
            throw $this->createAccessDeniedException();
        }
        $this->access->actor($companyId, 'manage');
        if (null === $id) {
            return $this->redirectToRoute('balance_accounts', ['create' => 1]);
        }
        $this->query->account($companyId, $id); // чужой или несуществующий счёт — 404

        return $this->redirectToRoute('balance_accounts', ['edit' => $id]);
    }
}

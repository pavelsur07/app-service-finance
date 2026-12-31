<?php

declare(strict_types=1);

namespace App\Balance\Controller;

use App\Balance\Application\EnsureBalanceStructureAction;
use App\Balance\Infrastructure\Http\BalanceApiSubscriber;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class BalanceAccountsController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly BalanceAccess $access,
        private readonly LedgerQuery $query,
        private readonly EnsureBalanceStructureAction $ensureStructure,
    ) {
    }

    #[Route('/balance/accounts', name: 'balance_accounts', methods: ['GET'])]
    public function __invoke(): Response
    {
        $companyId = $this->activeCompany->getActiveCompany()->getId();
        if (null === $companyId) {
            throw $this->createAccessDeniedException();
        }
        $this->access->actor($companyId);
        ($this->ensureStructure)($companyId); // структура и типовой справочник счетов, как на главной Баланса
        $permissions = $this->access->permissions($companyId);

        return $this->render('balance/accounts.html.twig', [
            'permissions' => $permissions,
            'book' => $this->query->book($companyId),
            'props' => [
                'companyId' => $companyId,
                'csrfToken' => $this->csrf->getToken(BalanceApiSubscriber::TOKEN_ID)->getValue(),
                'canManage' => $permissions['manage'],
            ],
        ]);
    }
}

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

#[IsGranted('ROLE_USER')]
final class BalancePeriodsController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly LedgerQuery $query,
    ) {
    }

    #[Route('/balance/periods', name: 'balance_periods', methods: ['GET'])]
    public function __invoke(): Response
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();

        return $this->render('balance/periods.html.twig', ['permissions' => $this->access->permissions($companyId), 'book' => $this->query->book($companyId)]);
    }
}

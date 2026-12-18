<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Продавцы в выписках — оболочка острова (страница `aliases`), данные и действия — `/api/cash/auto-rules/merchant-aliases*`. */
#[IsGranted(ModuleAccess::FINANCE_READ)]
final class CashMerchantAliasController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompanyService,
    ) {
    }

    #[Route('/cash-transaction-auto-rules/merchant-aliases', name: 'cash_merchant_aliases', methods: ['GET'])]
    public function __invoke(): Response
    {
        $this->activeCompanyService->getActiveCompany();

        return $this->render('cash_transaction_auto_rule/island.html.twig', ['page' => 'aliases', 'title' => 'Продавцы в выписках', 'props' => []]);
    }
}

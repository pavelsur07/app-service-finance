<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Controller;

use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Вкладка «РнП» раздела «План-Факт» (`docs/tasks/marketplace-sales-plan`). До подключения факта продаж —
 * пояснение и переход к плану.
 */
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
final class SalesPlanReportController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
    ) {
    }

    #[Route('/marketplace/sales-plan', name: 'marketplace_sales_plan_report', methods: ['GET'])]
    public function __invoke(): Response
    {
        $this->activeCompany->getActiveCompany();

        return $this->render('marketplace_sales_plan/report_stub.html.twig', ['activeTab' => 'report']);
    }
}

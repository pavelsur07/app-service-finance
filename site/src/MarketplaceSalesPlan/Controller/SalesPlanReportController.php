<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Controller;

use App\Company\Security\ModuleAccess;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFactFilter;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanPageFilter;
use App\MarketplaceSalesPlan\Application\Service\SalesPlanPageBuilder;
use App\MarketplaceSalesPlan\Domain\CohortMaturity;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Вкладка «РнП»: оболочка React-острова (`assets/react/modules/marketplace-sales-plan/features/report`),
 * данные — `/api/marketplace-sales-plan/report`. Прежний адрес файла (`?format=xlsx`) ведёт на его выгрузку.
 */
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
final class SalesPlanReportController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SalesPlanPageBuilder $pages,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/marketplace/sales-plan', name: 'marketplace_sales_plan_report', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        if ('xlsx' === $request->query->get('format')) {
            return $this->redirectToRoute('api_marketplace_sales_plan_report_export', array_diff_key($request->query->all(), ['format' => true, 'page' => true]));
        }

        $period = SalesPlanFactFilter::fromQuery([], $this->clock->now());

        return $this->render('marketplace_sales_plan/index.html.twig', [
            'island' => 'marketplace-sales-plan-report',
            'props' => [
                'companyId' => $companyId,
                'channelLabels' => SalesPlanPageFilter::CHANNELS,
                'tags' => $this->pages->tags($companyId),
                'pages' => [
                    'report' => $this->generateUrl('marketplace_sales_plan_report'),
                    'plan' => $this->generateUrl('marketplace_sales_plan_plan'),
                ],
                'defaultFrom' => $period->from->format('Y-m-d'),
                'defaultTo' => $period->to->format('Y-m-d'),
                'closeDays' => CohortMaturity::CLOSE_DAYS,
                'maxDays' => SalesPlanFactFilter::MAX_DAYS,
                'maxSkus' => SalesPlanFactFilter::MAX_SKUS,
                'routes' => [
                    'api' => $this->generateUrl('api_marketplace_sales_plan_report'),
                    'export' => $this->generateUrl('api_marketplace_sales_plan_report_export'),
                    'skus' => $this->generateUrl('api_marketplace_sales_plan_report_skus'),
                ],
            ],
        ]);
    }
}

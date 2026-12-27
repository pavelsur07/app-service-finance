<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Controller;

use App\Company\Security\ModuleAccess;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanPageFilter;
use App\MarketplaceSalesPlan\Application\Service\SalesPlanPageBuilder;
use App\MarketplaceSalesPlan\Infrastructure\Http\SalesPlanApiCsrfListener;
use App\MarketplaceSalesPlan\Infrastructure\Xlsx\SalesPlanXlsxReader;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Вкладка «План»: оболочка React-острова (`assets/react/modules/marketplace-sales-plan/features/plan`),
 * чтение и запись — `/api/marketplace-sales-plan/plan`.
 */
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
final class SalesPlanPlanController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SalesPlanPageBuilder $pages,
        private readonly CsrfTokenManagerInterface $csrfTokens,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/marketplace/sales-plan/plan', name: 'marketplace_sales_plan_plan', methods: ['GET'])]
    public function __invoke(): Response
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $api = $this->generateUrl('api_marketplace_sales_plan_plan');

        return $this->render('marketplace_sales_plan/index.html.twig', [
            'island' => 'marketplace-sales-plan-plan',
            'props' => [
                'companyId' => $companyId,
                'channelLabels' => SalesPlanPageFilter::CHANNELS,
                'tags' => $this->pages->tags($companyId),
                'pages' => [
                    'report' => $this->generateUrl('marketplace_sales_plan_report'),
                    'plan' => $this->generateUrl('marketplace_sales_plan_plan'),
                ],
                'defaultMonth' => $this->clock->now()->format('Y-m'),
                'canWrite' => $this->isGranted(ModuleAccess::MARKETPLACE_WRITE),
                'csrfToken' => $this->csrfTokens->getToken(SalesPlanApiCsrfListener::TOKEN_ID)->getValue(),
                'maxFileRows' => SalesPlanXlsxReader::MAX_ROWS,
                'routes' => [
                    'api' => $api,
                    'export' => $this->generateUrl('api_marketplace_sales_plan_plan_export'),
                    'listings' => $api.'/listings',
                    'fill' => $this->generateUrl('api_marketplace_sales_plan_plan_fill'),
                    'import' => $this->generateUrl('api_marketplace_sales_plan_plan_import'),
                    'apply' => $this->generateUrl('api_marketplace_sales_plan_plan_import_apply'),
                ],
            ],
        ]);
    }
}

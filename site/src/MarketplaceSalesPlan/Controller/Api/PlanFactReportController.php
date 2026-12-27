<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\MarketplaceSalesPlan\Api\Request\PlanFactRequest;
use App\MarketplaceSalesPlan\Api\Response\SalesPlanFactResponse;
use App\MarketplaceSalesPlan\Application\Service\SalesPlanFactBuilder;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Pagerfanta\Adapter\ArrayAdapter;
use Pagerfanta\Pagerfanta;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** «РнП» — план и факт продаж по дню заказа — для React-острова `/marketplace/sales-plan`. Ошибки — SalesPlanExceptionListener. */
#[OA\Tag(name: 'Marketplace Sales Plan')]
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
#[Route('/api/marketplace-sales-plan/report', name: 'api_marketplace_sales_plan_report', methods: ['GET'])]
final class PlanFactReportController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SalesPlanFactBuilder $builder,
        private readonly ClockInterface $clock,
    ) {
    }

    #[OA\Get(summary: 'План и факт продаж за период: «Динамика» или «Товары»', tags: ['Marketplace Sales Plan'])]
    #[OA\Response(response: 200, description: 'Строки и итоги', content: new OA\JsonContent(ref: new Model(type: SalesPlanFactResponse::class)))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Маркетплейсы»')]
    #[OA\Response(response: 409, description: 'Активная компания сменилась после открытия страницы: {error: {code: company_changed, message}}')]
    #[OA\Response(response: 422, description: 'Неверные параметры: {error: {code, message, fields?}}; code — validation_failed, invalid_sales_plan или page_out_of_range')]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: 422)] PlanFactRequest $request = new PlanFactRequest()): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $request->assertCompany($companyId);
        $filter = $request->filter($this->clock->now());
        $report = $this->builder->build($companyId, $filter);
        if ('listings' !== $filter->view) {
            // Период — не больше 366 дней: «Динамика» показывается целиком.
            return $this->json((new SalesPlanFactResponse($report, $filter, $report->rows, 1, $request->limit))->toArray());
        }
        $pager = new Pagerfanta(new ArrayAdapter($report->rows));
        $pager->setMaxPerPage($request->limit);
        $pager->setCurrentPage($request->page);

        return $this->json((new SalesPlanFactResponse($report, $filter, array_values([...$pager->getCurrentPageResults()]), $pager->getCurrentPage(), $request->limit))->toArray());
    }
}

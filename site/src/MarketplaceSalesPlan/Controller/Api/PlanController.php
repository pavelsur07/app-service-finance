<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\MarketplaceSalesPlan\Api\Request\PlanRequest;
use App\MarketplaceSalesPlan\Api\Response\SalesPlanResponse;
use App\MarketplaceSalesPlan\Application\Service\SalesPlanPageBuilder;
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

/** План месяца по листингам для React-острова `/marketplace/sales-plan/plan`. */
#[OA\Tag(name: 'Marketplace Sales Plan')]
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
#[Route('/api/marketplace-sales-plan/plan', name: 'api_marketplace_sales_plan_plan', methods: ['GET'])]
final class PlanController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SalesPlanPageBuilder $pages,
        private readonly ClockInterface $clock,
    ) {
    }

    #[OA\Get(summary: 'План продаж месяца по листингам', tags: ['Marketplace Sales Plan'])]
    #[OA\Response(response: 200, description: 'Страница листингов и итог', content: new OA\JsonContent(ref: new Model(type: SalesPlanResponse::class)))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Маркетплейсы»')]
    #[OA\Response(response: 409, description: 'Активная компания сменилась после открытия страницы: {error: {code: company_changed, message}}')]
    #[OA\Response(response: 422, description: 'Неверные параметры: {error: {code, message, fields?}}; code — validation_failed, invalid_sales_plan или page_out_of_range')]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: 422)] PlanRequest $request = new PlanRequest()): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $request->assertCompany($companyId);
        $filter = $request->filter($this->clock->now());
        $rows = $this->pages->rows($companyId, $filter);
        $pager = new Pagerfanta(new ArrayAdapter($rows));
        $pager->setMaxPerPage($request->limit);
        $pager->setCurrentPage($request->page);

        return $this->json((new SalesPlanResponse($filter, $rows, array_values([...$pager->getCurrentPageResults()]), $pager->getCurrentPage(), $request->limit))->toArray());
    }
}

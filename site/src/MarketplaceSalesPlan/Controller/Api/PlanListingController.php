<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\MarketplaceSalesPlan\Api\Request\PlanRequest;
use App\MarketplaceSalesPlan\Api\Response\SalesPlanListingResponse;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFactFilter;
use App\MarketplaceSalesPlan\Application\Service\SalesPlanBaseMonth;
use App\MarketplaceSalesPlan\Application\Service\SalesPlanFactBuilder;
use App\MarketplaceSalesPlan\Application\Service\SalesPlanPageBuilder;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Боковая панель «План»: месяц одного листинга компании, дни с планом и фактом. Чужой или неизвестный — 404. */
#[OA\Tag(name: 'Marketplace Sales Plan')]
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
#[Route('/api/marketplace-sales-plan/plan/listings/{id}', name: 'api_marketplace_sales_plan_plan_listing', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
final class PlanListingController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SalesPlanPageBuilder $pages,
        private readonly SalesPlanFactBuilder $facts,
        private readonly SalesPlanBaseMonth $baseMonth,
        private readonly ClockInterface $clock,
    ) {
    }

    #[OA\Get(summary: 'План и факт листинга по дням месяца', tags: ['Marketplace Sales Plan'])]
    #[OA\Response(response: 200, description: 'Месяц листинга', content: new OA\JsonContent(ref: new Model(type: SalesPlanListingResponse::class)))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Маркетплейсы»')]
    #[OA\Response(response: 409, description: 'Активная компания сменилась после открытия страницы: {error: {code: company_changed, message}}')]
    #[OA\Response(response: 404, description: 'Товара нет в плане компании')]
    #[OA\Response(response: 422, description: 'Неверные параметры: {error: {code, message, fields?}}')]
    public function __invoke(string $id, #[MapQueryString(validationFailedStatusCode: 422)] PlanRequest $request = new PlanRequest()): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $request->assertCompany($companyId);
        $filter = $request->filter($this->clock->now());
        $row = $this->pages->row($companyId, $id, $filter);
        $days = $this->facts->build($companyId, new SalesPlanFactFilter($filter->firstDay(), $filter->lastDay(), listingId: $row->listingId));

        return $this->json((new SalesPlanListingResponse($filter, $row, $days->rows, $this->baseMonth->choices($filter)))->toArray());
    }
}

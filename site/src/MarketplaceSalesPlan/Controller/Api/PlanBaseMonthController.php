<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\MarketplaceSalesPlan\Api\Request\PlanBaseMonthRequest;
use App\MarketplaceSalesPlan\Api\Response\SalesPlanBaseMonthResponse;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanPageFilter;
use App\MarketplaceSalesPlan\Application\Service\SalesPlanBaseMonth;
use App\MarketplaceSalesPlan\Application\Service\SalesPlanPageBuilder;
use App\MarketplaceSalesPlan\Exception\InvalidSalesPlanException;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** «Подставить» панели «План»: факт листинга за месяц-основу. Ничего не записывает. */
#[OA\Tag(name: 'Marketplace Sales Plan')]
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
#[Route('/api/marketplace-sales-plan/plan/listings/{id}/base', name: 'api_marketplace_sales_plan_plan_listing_base', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
final class PlanBaseMonthController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SalesPlanPageBuilder $pages,
        private readonly SalesPlanBaseMonth $baseMonth,
    ) {
    }

    #[OA\Get(summary: 'Факт листинга за месяц-основу', tags: ['Marketplace Sales Plan'])]
    #[OA\Response(response: 200, description: 'Что подставить в поля месяца', content: new OA\JsonContent(ref: new Model(type: SalesPlanBaseMonthResponse::class)))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Маркетплейсы»')]
    #[OA\Response(response: 404, description: 'Товара нет в плане компании')]
    #[OA\Response(response: 409, description: 'Активная компания сменилась после открытия страницы: {error: {code: company_changed, message}}')]
    #[OA\Response(response: 422, description: 'Неверный месяц или месяц-основа не из списка bases')]
    public function __invoke(string $id, #[MapQueryString(validationFailedStatusCode: 422)] PlanBaseMonthRequest $request = new PlanBaseMonthRequest()): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $request->assertCompany($companyId);
        $plan = new SalesPlanPageFilter($request->month);
        $base = $this->baseMonth->suggest($companyId, $this->pages->row($companyId, $id, $plan), $plan, $request->base)
            ?? throw new InvalidSalesPlanException('Месяц-основа — один из 12 месяцев до месяца плана, не позже прошлого.');

        return $this->json((new SalesPlanBaseMonthResponse($base))->toArray());
    }
}

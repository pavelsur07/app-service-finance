<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\MarketplaceSalesPlan\Api\Request\PlanFactRequest;
use App\MarketplaceSalesPlan\Api\Response\SalesPlanSkuOptionResponse;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanSkuOption;
use App\MarketplaceSalesPlan\Application\Service\SalesPlanPageBuilder;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Варианты фильтра «SKU» вкладки «РнП»: SKU компании под период и маркетплейс, выбранные — всегда. */
#[OA\Tag(name: 'Marketplace Sales Plan')]
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
#[Route('/api/marketplace-sales-plan/report/skus', name: 'api_marketplace_sales_plan_report_skus', methods: ['GET'])]
final class SkuOptionsController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SalesPlanPageBuilder $pages,
        private readonly ClockInterface $clock,
    ) {
    }

    #[OA\Get(summary: 'SKU для фильтра отчёта', tags: ['Marketplace Sales Plan'])]
    #[OA\Response(response: 200, description: 'Справочник целиком', content: new OA\JsonContent(required: ['items'], properties: [
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(ref: new Model(type: SalesPlanSkuOptionResponse::class))),
    ]))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Маркетплейсы»')]
    #[OA\Response(response: 409, description: 'Активная компания сменилась после открытия страницы: {error: {code: company_changed, message}}')]
    #[OA\Response(response: 422, description: 'Неверные параметры: {error: {code, message, fields?}}')]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: 422)] PlanFactRequest $request = new PlanFactRequest()): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $request->assertCompany($companyId);
        $options = $this->pages->skuOptions($companyId, $request->filter($this->clock->now()));

        return $this->json(['items' => array_map(static fn (SalesPlanSkuOption $option): array => (new SalesPlanSkuOptionResponse($option))->toArray(), $options)]);
    }
}

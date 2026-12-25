<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\MarketplaceEconomics\Api\Request\SelfBuyoutSalesRequest;
use App\MarketplaceEconomics\Api\Response\SelfBuyoutSaleResponse;
use App\MarketplaceEconomics\Application\Service\SelfBuyoutSales;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Продажи товара за день по ценам продавца — чтобы выбрать в отметке ту, что была самовыкупом. */
#[OA\Tag(name: 'MarketplaceEconomics')]
#[IsGranted('ROLE_COMPANY_USER')]
// подраздел «Маркетплейсов»: своё право «Самовыкупы» (ModuleAccessMap) и чтение маркетплейсов
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
#[Route('/api/marketplace-economics/self-buyouts/sales', name: 'api_marketplace_economics_self_buyouts_sales', methods: ['GET'])]
final class SelfBuyoutSalesController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SelfBuyoutSales $sales,
    ) {
    }

    #[OA\Get(summary: 'Продажи товара за день для отметки самовыкупа', tags: ['MarketplaceEconomics'])]
    #[OA\Response(response: 200, description: 'Продажи по ценам, дешёвые первыми; данных за день нет — пусто', content: new OA\JsonContent(required: ['items'], properties: [
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(ref: new Model(type: SelfBuyoutSaleResponse::class))),
    ]))]
    #[OA\Response(response: 422, description: 'Неверный товар или дата')]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: 422)] SelfBuyoutSalesRequest $request = new SelfBuyoutSalesRequest()): JsonResponse
    {
        $sales = $this->sales->ofDay((string) $this->activeCompany->getActiveCompany()->getId(), $request->listing_id, new \DateTimeImmutable($request->date));

        return $this->json(['items' => array_map(static fn ($sale): array => (new SelfBuyoutSaleResponse($sale))->toArray(), $sales)]);
    }
}

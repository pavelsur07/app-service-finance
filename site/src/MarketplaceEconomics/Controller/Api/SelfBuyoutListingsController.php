<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\MarketplaceEconomics\Api\Response\SelfBuyoutListingResponse;
use App\MarketplaceEconomics\Application\Service\SelfBuyoutListings;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Поиск активного товара компании для отметки: SKU, артикул продавца или название; не больше 20. */
#[OA\Tag(name: 'MarketplaceEconomics')]
#[IsGranted('ROLE_COMPANY_USER')]
// подраздел «Маркетплейсов»: своё право «Самовыкупы» (ModuleAccessMap) и чтение маркетплейсов
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
#[Route('/api/marketplace-economics/self-buyouts/listings', name: 'api_marketplace_economics_self_buyouts_listings', methods: ['GET'])]
final class SelfBuyoutListingsController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SelfBuyoutListings $listings,
    ) {
    }

    #[OA\Get(summary: 'Товары для отметки самовыкупа', tags: ['MarketplaceEconomics'])]
    #[OA\Parameter(name: 'q', in: 'query', required: false, schema: new OA\Schema(type: 'string', maxLength: 100))]
    #[OA\Response(response: 200, description: 'Товары', content: new OA\JsonContent(required: ['items'], properties: [
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(ref: new Model(type: SelfBuyoutListingResponse::class))),
    ]))]
    public function __invoke(Request $request): JsonResponse
    {
        $query = mb_substr(trim($request->query->getString('q')), 0, 100);
        $found = $this->listings->search((string) $this->activeCompany->getActiveCompany()->getId(), $query);

        return $this->json(['items' => array_map(static fn ($listing): array => (new SelfBuyoutListingResponse($listing))->toArray(), $found)]);
    }
}

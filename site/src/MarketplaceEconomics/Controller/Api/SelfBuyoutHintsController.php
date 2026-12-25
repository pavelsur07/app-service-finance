<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\MarketplaceEconomics\Api\Request\SelfBuyoutHintsRequest;
use App\MarketplaceEconomics\Api\Response\SelfBuyoutHintResponse;
use App\MarketplaceEconomics\Application\Service\SelfBuyoutHints;
use App\MarketplaceEconomics\Application\Service\SelfBuyoutListings;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Неотмеченные продажи, похожие на самовыкуп: много дешевле обычной цены товара. */
#[OA\Tag(name: 'MarketplaceEconomics')]
#[IsGranted('ROLE_COMPANY_USER')]
// подраздел «Маркетплейсов»: своё право «Самовыкупы» (ModuleAccessMap) и чтение маркетплейсов
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
#[Route('/api/marketplace-economics/self-buyouts/hints', name: 'api_marketplace_economics_self_buyouts_hints', methods: ['GET'])]
final class SelfBuyoutHintsController extends AbstractController
{
    /** Свежие подсказки; остальные появятся, когда эти отметят, или в более коротком периоде. */
    private const LIMIT = 200;

    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SelfBuyoutHints $hints,
        private readonly SelfBuyoutListings $listings,
    ) {
    }

    #[OA\Get(summary: 'Продажи, похожие на самовыкуп', tags: ['MarketplaceEconomics'])]
    #[OA\Response(response: 200, description: 'Свежие первыми, не больше 200', content: new OA\JsonContent(required: ['items', 'total'], properties: [
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(ref: new Model(type: SelfBuyoutHintResponse::class))),
        new OA\Property(property: 'total', type: 'integer'),
    ]))]
    #[OA\Response(response: 422, description: 'Неверный период')]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: 422)] SelfBuyoutHintsRequest $request = new SelfBuyoutHintsRequest()): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $hints = $this->hints->forPeriod($companyId, ...$request->period());
        $shown = \array_slice($hints, 0, self::LIMIT);
        $listings = $this->listings->byIds($companyId, array_map(static fn ($sale): string => $sale->listingId, $shown));
        $items = [];
        foreach ($shown as $sale) {
            // удалённый товар отметить нельзя
            if (isset($listings[$sale->listingId])) {
                $items[] = (new SelfBuyoutHintResponse($sale, $listings[$sale->listingId]))->toArray();
            }
        }

        return $this->json(['items' => $items, 'total' => \count($hints)]);
    }
}

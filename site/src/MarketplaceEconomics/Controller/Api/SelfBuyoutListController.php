<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\MarketplaceEconomics\Api\Request\SelfBuyoutListRequest;
use App\MarketplaceEconomics\Api\Response\SelfBuyoutResponse;
use App\MarketplaceEconomics\Api\Response\SelfBuyoutTotalsResponse;
use App\MarketplaceEconomics\Application\Action\RefreshEconomicsDayAction;
use App\MarketplaceEconomics\Application\Service\SelfBuyoutListings;
use App\MarketplaceEconomics\Application\Service\SelfBuyoutSales;
use App\MarketplaceEconomics\Infrastructure\Query\SelfBuyoutStore;
use App\Shared\Service\ActiveCompanyService;
use Doctrine\DBAL\Query\QueryBuilder;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Pagerfanta\Doctrine\DBAL\QueryAdapter;
use Pagerfanta\Pagerfanta;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Отметки самовыкупа компании за период: сколько отмечено и сколько учтено экономикой дня
 * (не больше проданных за день штук товара, с ценой — проданных по ней); `pending` — день ещё пересчитывается.
 */
#[OA\Tag(name: 'MarketplaceEconomics')]
#[IsGranted('ROLE_COMPANY_USER')]
// подраздел «Маркетплейсов»: своё право «Самовыкупы» (ModuleAccessMap) и чтение маркетплейсов
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
#[Route('/api/marketplace-economics/self-buyouts', name: 'api_marketplace_economics_self_buyouts', methods: ['GET'])]
final class SelfBuyoutListController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SelfBuyoutStore $selfBuyouts,
        private readonly SelfBuyoutListings $listings,
        private readonly SelfBuyoutSales $sales,
    ) {
    }

    #[OA\Get(summary: 'Отметки самовыкупа за период', tags: ['MarketplaceEconomics'])]
    #[OA\Response(response: 200, description: 'Страница отметок', content: new OA\JsonContent(required: ['items', 'totals', 'page', 'limit', 'total'], properties: [
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(ref: new Model(type: SelfBuyoutResponse::class))),
        new OA\Property(property: 'totals', ref: new Model(type: SelfBuyoutTotalsResponse::class)),
        new OA\Property(property: 'page', type: 'integer'),
        new OA\Property(property: 'limit', type: 'integer'),
        new OA\Property(property: 'total', type: 'integer'),
    ]))]
    #[OA\Response(response: 422, description: 'Неверный период или страница')]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: 422)] SelfBuyoutListRequest $request = new SelfBuyoutListRequest()): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        [$from, $to] = $request->period();
        $pager = Pagerfanta::createForCurrentPageWithMaxPerPage(
            new QueryAdapter($this->selfBuyouts->listQuery($companyId, $from, $to, RefreshEconomicsDayAction::RULES_VERSION),
                static fn (QueryBuilder $count): QueryBuilder => $count->select('COUNT(*) AS total_results')->resetOrderBy()->setMaxResults(1)),
            $request->page,
            $request->limit,
        );
        $rows = $this->sales->describe($companyId, array_map(SelfBuyoutStore::row(...), iterator_to_array($pager->getCurrentPageResults(), false)));
        $listings = $this->listings->byIds($companyId, array_map(static fn ($row): string => $row->listingId, $rows));

        return $this->json([
            'items' => array_map(static fn ($row): array => (new SelfBuyoutResponse($row, $listings[$row->listingId] ?? null))->toArray(), $rows),
            'totals' => (new SelfBuyoutTotalsResponse($this->selfBuyouts->totals($companyId, $from, $to, RefreshEconomicsDayAction::RULES_VERSION)))->toArray(),
            'page' => $pager->getCurrentPage(),
            'limit' => $pager->getMaxPerPage(),
            'total' => $pager->getNbResults(),
        ]);
    }
}

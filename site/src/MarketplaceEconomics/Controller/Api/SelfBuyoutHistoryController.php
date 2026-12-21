<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Controller\Api;

use App\Company\Facade\CompanyFacade;
use App\Company\Security\ModuleAccess;
use App\MarketplaceEconomics\Api\Request\SelfBuyoutHistoryRequest;
use App\MarketplaceEconomics\Api\Response\SelfBuyoutHistoryResponse;
use App\MarketplaceEconomics\Application\Service\SelfBuyoutListings;
use App\MarketplaceEconomics\Infrastructure\Query\SelfBuyoutAudit;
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

/** Журнал изменений отметок самовыкупа компании: кто, когда, что изменил; новые сверху. */
#[OA\Tag(name: 'MarketplaceEconomics')]
#[IsGranted('ROLE_COMPANY_USER')]
// подраздел «Маркетплейсов»: своё право «Самовыкупы» (ModuleAccessMap) и чтение маркетплейсов
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
#[Route('/api/marketplace-economics/self-buyouts/history', name: 'api_marketplace_economics_self_buyouts_history', methods: ['GET'])]
final class SelfBuyoutHistoryController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SelfBuyoutAudit $audit,
        private readonly SelfBuyoutListings $listings,
        private readonly CompanyFacade $companies,
    ) {
    }

    #[OA\Get(summary: 'Журнал изменений отметок самовыкупа', tags: ['MarketplaceEconomics'])]
    #[OA\Response(response: 200, description: 'Страница журнала', content: new OA\JsonContent(required: ['items', 'page', 'limit', 'total'], properties: [
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(ref: new Model(type: SelfBuyoutHistoryResponse::class))),
        new OA\Property(property: 'page', type: 'integer'),
        new OA\Property(property: 'limit', type: 'integer'),
        new OA\Property(property: 'total', type: 'integer'),
    ]))]
    #[OA\Response(response: 422, description: 'Неверная страница')]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: 422)] SelfBuyoutHistoryRequest $request = new SelfBuyoutHistoryRequest()): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $pager = Pagerfanta::createForCurrentPageWithMaxPerPage(
            new QueryAdapter($this->audit->historyQuery($companyId),
                static fn (QueryBuilder $count): QueryBuilder => $count->select('COUNT(*) AS total_results')->resetOrderBy()->setMaxResults(1)),
            $request->page,
            $request->limit,
        );
        /** @var list<array{id: string, entity_id: string, action: string, diff: ?string, actor_user_id: ?string, created_at: string}> $rows */
        $rows = iterator_to_array($pager->getCurrentPageResults(), false);
        $listings = $this->listings->byIds($companyId, array_values(array_filter(array_map(static fn (array $row): ?string => SelfBuyoutHistoryResponse::listingId($row['diff']), $rows))));
        $actors = $this->companies->userEmails(array_values(array_filter(array_column($rows, 'actor_user_id'))));

        return $this->json([
            'items' => array_map(static fn (array $row): array => (new SelfBuyoutHistoryResponse($row, $listings, $actors))->toArray(), $rows),
            'page' => $pager->getCurrentPage(),
            'limit' => $pager->getMaxPerPage(),
            'total' => $pager->getNbResults(),
        ]);
    }
}

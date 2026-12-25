<?php

declare(strict_types=1);

namespace App\MarketplaceAnalytics\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\Marketplace\Enum\MarketplaceType;
use App\MarketplaceAnalytics\Infrastructure\Query\UnitExtendedQuery;
use App\Shared\Service\ActiveCompanyService;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route(
    '/api/marketplace-analytics/unit-extended',
    name: 'marketplace_analytics_api_unit_extended',
    methods: ['GET'],
)]
#[IsGranted('ROLE_COMPANY_USER')]
final class UnitExtendedController extends AbstractController
{
    private const MAX_SEARCH_LENGTH = 255;
    private const MAX_TAGS = 100;

    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly UnitExtendedQuery $unitExtendedQuery,
    ) {
    }

    public function __invoke(Request $request): JsonResponse
    {
        $company = $this->companyService->getActiveCompany();
        $companyId = (string) $company->getId();

        $marketplace = $request->query->get('marketplace');
        if (null === $marketplace || '' === $marketplace) {
            $marketplace = null;
        } else {
            $validValues = array_map(
                static fn (MarketplaceType $t): string => $t->value,
                MarketplaceType::cases(),
            );
            if (!in_array($marketplace, $validValues, true)) {
                return $this->json([
                    'error' => 'Invalid marketplace. Allowed: '.implode(', ', $validValues),
                ], 422);
            }
        }

        $periodFrom = $request->query->get('periodFrom', '');
        $periodTo = $request->query->get('periodTo', '');

        if ('' === $periodFrom || '' === $periodTo) {
            return $this->json(['error' => 'periodFrom and periodTo are required'], 422);
        }

        if ($periodFrom > $periodTo) {
            return $this->json(['error' => 'periodFrom must be <= periodTo'], 422);
        }

        $search = $request->query->get('search');
        $search = is_string($search) ? trim($search) : '';
        if (\mb_strlen($search) > self::MAX_SEARCH_LENGTH) {
            return $this->json(['error' => 'search must be <= 255 characters'], 422);
        }
        $search = '' !== $search ? $search : null;

        $tagIds = $request->query->all('tags');
        foreach ($tagIds as $tagId) {
            if (!is_string($tagId) || !Uuid::isValid($tagId)) {
                return $this->json(['error' => 'tags must be a list of uuids'], 422);
            }
        }
        if (count($tagIds) > self::MAX_TAGS) {
            return $this->json(['error' => 'too many tags (max '.self::MAX_TAGS.')'], 422);
        }
        /** @var list<string> $tagIds */
        $tagIds = array_values($tagIds);
        $tagsMatchAll = 'all' === $request->query->get('tagsMatch');
        $withTagSummary = $request->query->getBoolean('withTagSummary');

        $result = $this->unitExtendedQuery->execute(
            $companyId,
            $marketplace,
            $periodFrom,
            $periodTo,
            search: $search,
            tagIds: $tagIds,
            selfBuyouts: $this->isGranted(ModuleAccess::SELF_BUYOUTS_READ) && '0' !== $request->query->get('self_buyouts'),
            tagsMatchAll: $tagsMatchAll,
            withTagSummary: $withTagSummary,
        );

        return $this->json($result);
    }
}

<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Controller;

use App\Marketplace\Facade\ListingCategoryFacadeInterface;
use App\Marketplace\Facade\ListingTagFacade;
use App\MarketplaceEconomics\Api\Request\SkuEconomicsRequest;
use App\MarketplaceEconomics\Application\DTO\SkuEconomicsFilter;
use App\MarketplaceEconomics\Infrastructure\Http\SelfBuyoutApiCsrfListener;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Страница отчёта R1 «Экономика SKU» (`stages/stage-5.md` §2.3): shell React-острова
 * `marketplace-economics-sku`. Отчёт и xlsx остров берёт с `/api/marketplace-economics/sku`,
 * параметры адреса разбирает сам; страница отдаёт только справочники компании и адреса.
 * Работает параллельно легаси `/marketplace-analytics/unit-extended`.
 */
#[IsGranted('ROLE_COMPANY_USER')]
final class SkuEconomicsController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly ListingTagFacade $tags,
        private readonly ListingCategoryFacadeInterface $categories,
        private readonly ClockInterface $clock,
        private readonly CsrfTokenManagerInterface $csrf,
    ) {
    }

    #[Route('/marketplace/economics', name: 'marketplace_economics_sku', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $query = $request->query->all();
        // Прежняя ссылка на файл `?format=xlsx` — на API экспорта с теми же параметрами.
        if ('xlsx' === ($query['format'] ?? null)) {
            unset($query['format'], $query['page']);
            // старый скаляр `?category=<uuid>`: API принимает только список
            if (\is_string($query['category'] ?? null)) {
                $query['category'] = [$query['category']];
            }

            return $this->redirectToRoute('api_marketplace_economics_sku_export', $query);
        }
        $period = SkuEconomicsRequest::defaultPeriod($this->clock->now()->setTime(0, 0));

        return $this->render('marketplace_economics/sku.html.twig', ['props' => [
            'companyId' => $companyId,
            'defaultFrom' => $period['from'],
            'defaultTo' => $period['to'],
            'categories' => array_map(static fn ($category): array => ['id' => $category->id, 'name' => $category->name], $this->categories->list($companyId)),
            'tags' => array_map(static fn ($tag): array => ['id' => $tag->id, 'name' => $tag->name], $this->tags->list($companyId)),
            'channelLabels' => SkuEconomicsFilter::CHANNELS,
            // токен изменяющих запросов отметок самовыкупа: заголовок X-CSRF-Token
            'csrfToken' => $this->csrf->getToken(SelfBuyoutApiCsrfListener::TOKEN_ID)->getValue(),
            'routes' => [
                'api' => $this->generateUrl('api_marketplace_economics_sku'),
                'export' => $this->generateUrl('api_marketplace_economics_sku_export'),
                'selfBuyouts' => $this->generateUrl('api_marketplace_economics_self_buyouts'),
                'selfBuyoutListings' => $this->generateUrl('api_marketplace_economics_self_buyouts_listings'),
                'selfBuyoutImport' => $this->generateUrl('api_marketplace_economics_self_buyouts_import'),
                'dynamics' => $this->generateUrl('marketplace_economics_dynamics'),
                'plProjection' => $this->generateUrl('marketplace_pl_projection'),
                'quality' => $this->generateUrl('marketplace_economics_quality'),
                'legacyReport' => $this->generateUrl('marketplace_analytics_unit_extended_index'),
                'listings' => $this->generateUrl('marketplace_listings_index'),
                'connections' => $this->generateUrl('marketplace_connections_index'),
            ],
        ]]);
    }
}

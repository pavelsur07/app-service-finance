<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Controller;

use App\Company\Security\ModuleAccess;
use App\MarketplaceEconomics\Application\DTO\SkuEconomicsFilter;
use App\MarketplaceEconomics\Infrastructure\Http\SelfBuyoutApiCsrfListener;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Вкладка «Самовыкупы» раздела «Экономика SKU»: shell React-острова `marketplace-economics-self-buyouts`.
 * Отметки остров читает и пишет через `/api/marketplace-economics/self-buyouts`; страница отдаёт адреса,
 * период по умолчанию, токен изменяющих запросов и право записи.
 */
#[IsGranted('ROLE_COMPANY_USER')]
// подраздел «Маркетплейсов»: своё право «Самовыкупы» (ModuleAccessMap) и чтение маркетплейсов
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
final class SelfBuyoutsController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly ClockInterface $clock,
        private readonly CsrfTokenManagerInterface $csrf,
    ) {
    }

    #[Route('/marketplace/economics/self-buyouts', name: 'marketplace_economics_self_buyouts', methods: ['GET'])]
    public function __invoke(): Response
    {
        $today = $this->clock->now()->setTime(0, 0);

        return $this->render('marketplace_economics/self_buyouts.html.twig', ['props' => [
            'companyId' => (string) $this->activeCompany->getActiveCompany()->getId(),
            'defaultFrom' => $today->modify('-30 days')->format('Y-m-d'),
            'defaultTo' => $today->format('Y-m-d'),
            'today' => $today->format('Y-m-d'),
            'canWrite' => $this->isGranted(ModuleAccess::SELF_BUYOUTS_WRITE),
            'csrfToken' => $this->csrf->getToken(SelfBuyoutApiCsrfListener::TOKEN_ID)->getValue(),
            'channelLabels' => SkuEconomicsFilter::CHANNELS,
            'routes' => [
                'list' => $this->generateUrl('api_marketplace_economics_self_buyouts'),
                'listings' => $this->generateUrl('api_marketplace_economics_self_buyouts_listings'),
                'sales' => $this->generateUrl('api_marketplace_economics_self_buyouts_sales'),
                'hints' => $this->generateUrl('api_marketplace_economics_self_buyouts_hints'),
                'import' => $this->generateUrl('api_marketplace_economics_self_buyouts_import'),
                'history' => $this->generateUrl('api_marketplace_economics_self_buyouts_history'),
                'template' => $this->generateUrl('api_marketplace_economics_self_buyouts_template'),
                'sku' => $this->generateUrl('marketplace_economics_sku'),
                'legacyReport' => $this->generateUrl('marketplace_analytics_unit_extended_index'),
                'dynamics' => $this->generateUrl('marketplace_economics_dynamics'),
                'plProjection' => $this->generateUrl('marketplace_pl_projection'),
                'quality' => $this->generateUrl('marketplace_economics_quality'),
            ],
        ]]);
    }
}

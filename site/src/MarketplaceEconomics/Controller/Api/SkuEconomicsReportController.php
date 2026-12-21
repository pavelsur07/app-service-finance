<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\Marketplace\Facade\MarketplaceFacade;
use App\MarketplaceEconomics\Api\Request\SkuEconomicsRequest;
use App\MarketplaceEconomics\Api\Response\SkuEconomicsResponse;
use App\MarketplaceEconomics\Application\Service\SkuEconomicsReportBuilder;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Pagerfanta\Adapter\ArrayAdapter;
use Pagerfanta\Pagerfanta;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Отчёт R1 «Экономика SKU» для React-острова страницы `/marketplace/economics`.
 * Ошибки — `{error: {code, message, fields?}}` (MarketplaceEconomicsExceptionListener).
 */
#[OA\Tag(name: 'Marketplace Economics')]
#[IsGranted('ROLE_COMPANY_USER')]
#[Route('/api/marketplace-economics/sku', name: 'api_marketplace_economics_sku', methods: ['GET'])]
final class SkuEconomicsReportController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SkuEconomicsReportBuilder $reports,
        private readonly MarketplaceFacade $marketplace,
        private readonly ClockInterface $clock,
    ) {
    }

    #[OA\Get(summary: 'Экономика SKU активной компании за период', tags: ['Marketplace Economics'])]
    #[OA\Response(response: 200, description: 'Страница строк или группы, итоги', content: new OA\JsonContent(ref: new Model(type: SkuEconomicsResponse::class)))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Маркетплейсы»')]
    #[OA\Response(response: 409, description: 'Активная компания сменилась после открытия страницы: {error: {code: company_changed, message}}')]
    #[OA\Response(response: 422, description: 'Неверные параметры: {error: {code, message, fields?}}; code — validation_failed, invalid_report_filter или page_out_of_range')]
    public function __invoke(
        #[MapQueryString(validationFailedStatusCode: 422)] SkuEconomicsRequest $request = new SkuEconomicsRequest(),
    ): JsonResponse {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $request->assertCompany($companyId);
        $filter = $request->filter($this->clock->now()->setTime(0, 0), $this->isGranted(ModuleAccess::SELF_BUYOUTS_READ));
        $report = $this->reports->build($companyId, $filter, includeStock: true);

        // По категориям и тегам — все группы разом: их немного, листинги — по ссылке группы.
        $pager = new Pagerfanta(new ArrayAdapter(null === $report->groupBy ? $report->rows : []));
        $pager->setMaxPerPage($request->limit);
        if (null === $report->groupBy) {
            $pager->setCurrentPage($request->page);
        }

        return $this->json((new SkuEconomicsResponse(
            $report,
            array_values([...$pager->getCurrentPageResults()]),
            $pager->getNbResults(),
            $pager->getCurrentPage(),
            $request->limit,
            // выбранный кабинет — и без витрины за период (старая ссылка, другой период)
            $this->marketplace->getConnectionLabels($companyId, [...$report->connections, ...array_filter([$filter->connectionRef])]),
        ))->toArray());
    }
}

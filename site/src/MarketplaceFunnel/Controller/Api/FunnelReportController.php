<?php

declare(strict_types=1);

namespace App\MarketplaceFunnel\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\MarketplaceFunnel\Api\Request\FunnelRequest;
use App\MarketplaceFunnel\Api\Response\FunnelResponse;
use App\MarketplaceFunnel\Application\Service\FunnelReportBuilder;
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

/** Воронка продаж для React-острова страницы `/marketplace/funnel`. Ошибки — MarketplaceFunnelExceptionListener. */
#[OA\Tag(name: 'Marketplace Funnel')]
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
#[Route('/api/marketplace-funnel', name: 'api_marketplace_funnel', methods: ['GET'])]
final class FunnelReportController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly FunnelReportBuilder $reports,
        private readonly ClockInterface $clock,
    ) {
    }

    #[OA\Get(summary: 'Воронка продаж активной компании по товарам за период', tags: ['Marketplace Funnel'])]
    #[OA\Response(response: 200, description: 'Страница товаров и итог', content: new OA\JsonContent(ref: new Model(type: FunnelResponse::class)))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Маркетплейсы»')]
    #[OA\Response(response: 409, description: 'Активная компания сменилась после открытия страницы: {error: {code: company_changed, message}}')]
    #[OA\Response(response: 422, description: 'Неверные параметры: {error: {code, message, fields?}}; code — validation_failed, invalid_report_filter или page_out_of_range')]
    public function __invoke(
        #[MapQueryString(validationFailedStatusCode: 422)] FunnelRequest $request = new FunnelRequest(),
    ): JsonResponse {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $request->assertCompany($companyId);
        [$from, $to] = $request->period($this->clock->now()->setTime(0, 0));
        $report = $this->reports->build($companyId, $from, $to, '' === $request->channel ? null : $request->channel, $request->q, $request->sort, 'asc' !== $request->dir, '' === $request->source ? 'total' : $request->source);

        $pager = new Pagerfanta(new ArrayAdapter($report->rows));
        $pager->setMaxPerPage($request->limit);
        $pager->setCurrentPage($request->page);

        return $this->json((new FunnelResponse($report, array_values([...$pager->getCurrentPageResults()]), $pager->getCurrentPage(), $request->limit))->toArray());
    }
}

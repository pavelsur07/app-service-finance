<?php

declare(strict_types=1);

namespace App\MarketplaceFunnel\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\MarketplaceFunnel\Api\Request\FunnelRequest;
use App\MarketplaceFunnel\Application\Service\FunnelReportBuilder;
use App\MarketplaceFunnel\Infrastructure\Export\FunnelXlsxExporter;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Воронка файлом: те же параметры и порядок строк, что у таблицы; `page` и `limit` не действуют. */
#[OA\Tag(name: 'Marketplace Funnel')]
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
#[Route('/api/marketplace-funnel/export', name: 'api_marketplace_funnel_export', methods: ['GET'])]
final class FunnelExportController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly FunnelReportBuilder $reports,
        private readonly FunnelXlsxExporter $exporter,
        private readonly ClockInterface $clock,
    ) {
    }

    #[OA\Get(summary: 'Воронка продаж файлом xlsx', tags: ['Marketplace Funnel'])]
    #[OA\Response(response: 200, description: 'Файл xlsx', content: new OA\MediaType(mediaType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', schema: new OA\Schema(type: 'string', format: 'binary')))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Маркетплейсы»')]
    #[OA\Response(response: 409, description: 'Активная компания сменилась после открытия страницы: {error: {code: company_changed, message}}')]
    #[OA\Response(response: 422, description: 'Неверные параметры: {error: {code, message, fields?}}; code — validation_failed или invalid_report_filter')]
    public function __invoke(
        #[MapQueryString(validationFailedStatusCode: 422)] FunnelRequest $request = new FunnelRequest(),
    ): BinaryFileResponse {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $request->assertCompany($companyId);
        [$from, $to] = $request->period($this->clock->now()->setTime(0, 0));
        $report = $this->reports->build($companyId, $from, $to, '' === $request->channel ? null : $request->channel, $request->q, $request->sort, 'asc' !== $request->dir, '' === $request->source ? 'total' : $request->source);

        return $this->exporter->response($report);
    }
}

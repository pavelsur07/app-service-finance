<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\MarketplaceEconomics\Api\Request\SkuEconomicsRequest;
use App\MarketplaceEconomics\Application\Service\SkuEconomicsReportBuilder;
use App\MarketplaceEconomics\Infrastructure\Export\SkuEconomicsXlsxExporter;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Отчёт R1 файлом: те же параметры и тот же порядок строк, что у таблицы; `page` и `limit` не действуют. */
#[OA\Tag(name: 'Marketplace Economics')]
#[IsGranted('ROLE_COMPANY_USER')]
#[Route('/api/marketplace-economics/sku/export', name: 'api_marketplace_economics_sku_export', methods: ['GET'])]
final class SkuEconomicsExportController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SkuEconomicsReportBuilder $reports,
        private readonly SkuEconomicsXlsxExporter $exporter,
        private readonly ClockInterface $clock,
    ) {
    }

    #[OA\Get(summary: 'Экономика SKU файлом xlsx', tags: ['Marketplace Economics'])]
    #[OA\Response(response: 200, description: 'Файл xlsx', content: new OA\MediaType(mediaType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', schema: new OA\Schema(type: 'string', format: 'binary')))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Маркетплейсы»')]
    #[OA\Response(response: 409, description: 'Активная компания сменилась после открытия страницы: {error: {code: company_changed, message}}')]
    #[OA\Response(response: 422, description: 'Неверные параметры: {error: {code, message, fields?}}')]
    public function __invoke(
        #[MapQueryString(validationFailedStatusCode: 422)] SkuEconomicsRequest $request = new SkuEconomicsRequest(),
    ): BinaryFileResponse {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $request->assertCompany($companyId);
        $filter = $request->filter($this->clock->now()->setTime(0, 0), $this->isGranted(ModuleAccess::SELF_BUYOUTS_READ));

        return $this->exporter->response($this->reports->build($companyId, $filter, includeStock: true), $filter->allocated, $filter->selfBuyouts);
    }
}

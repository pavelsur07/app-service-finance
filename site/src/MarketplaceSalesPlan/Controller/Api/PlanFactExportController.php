<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\MarketplaceSalesPlan\Api\Request\PlanFactRequest;
use App\MarketplaceSalesPlan\Application\Service\SalesPlanFactBuilder;
use App\MarketplaceSalesPlan\Infrastructure\Export\SalesPlanFactXlsxExporter;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** «РнП» файлом: тот же вид, отбор и порядок строк; `page` и `limit` не действуют. */
#[OA\Tag(name: 'Marketplace Sales Plan')]
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
#[Route('/api/marketplace-sales-plan/report/export', name: 'api_marketplace_sales_plan_report_export', methods: ['GET'])]
final class PlanFactExportController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SalesPlanFactBuilder $builder,
        private readonly SalesPlanFactXlsxExporter $exporter,
        private readonly ClockInterface $clock,
    ) {
    }

    #[OA\Get(summary: 'План и факт продаж файлом xlsx', tags: ['Marketplace Sales Plan'])]
    #[OA\Response(response: 200, description: 'Файл xlsx', content: new OA\MediaType(mediaType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', schema: new OA\Schema(type: 'string', format: 'binary')))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Маркетплейсы»')]
    #[OA\Response(response: 409, description: 'Активная компания сменилась после открытия страницы: {error: {code: company_changed, message}}')]
    #[OA\Response(response: 422, description: 'Неверные параметры: {error: {code, message, fields?}}')]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: 422)] PlanFactRequest $request = new PlanFactRequest()): BinaryFileResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $request->assertCompany($companyId);
        $filter = $request->filter($this->clock->now());
        $report = $this->builder->build($companyId, $filter);

        $file = tempnam(sys_get_temp_dir(), 'rnp_');
        if (false === $file) {
            throw new \RuntimeException('Не удалось создать временный файл выгрузки РнП.');
        }
        try {
            $this->exporter->write($report, $filter->view, $file);
        } catch (\Throwable $exception) {
            @unlink($file);

            throw $exception;
        }

        $response = new BinaryFileResponse($file);
        $response->deleteFileAfterSend(true);
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->setContentDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, sprintf('rnp_%s_%s.xlsx', $filter->from->format('Y-m-d'), $filter->to->format('Y-m-d')));
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate');

        return $response;
    }
}

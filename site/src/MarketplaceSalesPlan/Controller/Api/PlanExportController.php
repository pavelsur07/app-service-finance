<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\MarketplaceSalesPlan\Api\Request\PlanRequest;
use App\MarketplaceSalesPlan\Application\Service\SalesPlanPageBuilder;
use App\MarketplaceSalesPlan\Infrastructure\Xlsx\SalesPlanXlsxWriter;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * «Скачать план»: листинги фильтра × дни месяца, текущий план и себестоимость листинга — файл для правки
 * и загрузки обратно.
 */
#[OA\Tag(name: 'Marketplace Sales Plan')]
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
#[Route('/api/marketplace-sales-plan/plan/export', name: 'api_marketplace_sales_plan_plan_export', methods: ['GET'])]
final class PlanExportController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SalesPlanPageBuilder $pages,
        private readonly SalesPlanXlsxWriter $writer,
        private readonly ClockInterface $clock,
    ) {
    }

    #[OA\Get(summary: 'План продаж месяца по дням файлом xlsx', tags: ['Marketplace Sales Plan'])]
    #[OA\Response(response: 200, description: 'Файл xlsx', content: new OA\MediaType(mediaType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', schema: new OA\Schema(type: 'string', format: 'binary')))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Маркетплейсы»')]
    #[OA\Response(response: 409, description: 'Активная компания сменилась после открытия страницы: {error: {code: company_changed, message}}')]
    #[OA\Response(response: 422, description: 'Неверные параметры: {error: {code, message, fields?}} или под фильтр попадает больше 60 000 строк')]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: 422)] PlanRequest $request = new PlanRequest()): BinaryFileResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $request->assertCompany($companyId);
        $filter = $request->filter($this->clock->now());
        $rows = $this->pages->exportRows($companyId, $filter);

        $file = tempnam(sys_get_temp_dir(), 'sales_plan_');
        if (false === $file) {
            throw new \RuntimeException('Не удалось создать временный файл выгрузки плана.');
        }
        try {
            $this->writer->write($rows, $file);
        } catch (\Throwable $exception) {
            @unlink($file);

            throw $exception;
        }

        $response = new BinaryFileResponse($file);
        $response->deleteFileAfterSend(true);
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->setContentDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, sprintf('sales-plan_%s.xlsx', $filter->month));
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate');

        return $response;
    }
}

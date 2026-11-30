<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Controller;

use App\Company\Security\ModuleAccess;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanPageFilter;
use App\MarketplaceSalesPlan\Application\Service\SalesPlanPageBuilder;
use App\MarketplaceSalesPlan\Exception\InvalidSalesPlanException;
use App\MarketplaceSalesPlan\Infrastructure\Xlsx\SalesPlanXlsxWriter;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * «Скачать план»: листинги фильтра × дни месяца, текущий план и себестоимость листинга — файл для правки
 * и загрузки обратно.
 */
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
final class SalesPlanFileExportController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SalesPlanPageBuilder $pages,
        private readonly SalesPlanXlsxWriter $writer,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/marketplace/sales-plan/plan/file', name: 'marketplace_sales_plan_file_export', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();

        try {
            $filter = SalesPlanPageFilter::fromQuery($request->query->all(), $this->clock->now());
            $rows = $this->pages->exportRows($companyId, $filter);
        } catch (InvalidSalesPlanException $e) {
            $this->addFlash('danger', $e->getMessage());

            return $this->redirectToRoute('marketplace_sales_plan_plan', $request->query->all());
        }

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

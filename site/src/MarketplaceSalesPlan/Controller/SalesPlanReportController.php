<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Controller;

use App\Company\Security\ModuleAccess;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFactFilter;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFactReport;
use App\MarketplaceSalesPlan\Application\Service\SalesPlanFactBuilder;
use App\MarketplaceSalesPlan\Application\Service\SalesPlanPageBuilder;
use App\MarketplaceSalesPlan\Exception\InvalidSalesPlanException;
use App\MarketplaceSalesPlan\Infrastructure\Export\SalesPlanFactXlsxExporter;
use App\Shared\Service\ActiveCompanyService;
use Pagerfanta\Adapter\ArrayAdapter;
use Pagerfanta\Pagerfanta;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Вкладка «РнП»: план и факт продаж по дню заказа — «Динамика» по дням, неделям, месяцам или «Товары»
 * за период; `?format=xlsx` — тот же вид файлом.
 */
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
final class SalesPlanReportController extends AbstractController
{
    public const int PER_PAGE = 50;

    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SalesPlanFactBuilder $builder,
        private readonly SalesPlanPageBuilder $pages,
        private readonly SalesPlanFactXlsxExporter $exporter,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/marketplace/sales-plan', name: 'marketplace_sales_plan_report', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $today = $this->clock->now();
        $view = [
            'activeTab' => 'report',
            'filter' => SalesPlanFactFilter::fromQuery([], $today),
            'report' => null,
            'rows' => [],
            'pager' => null,
            'tags' => $this->pages->tags($companyId),
            'skuOptions' => [],
            'error' => null,
        ];

        try {
            $filter = SalesPlanFactFilter::fromQuery($request->query->all(), $today);
            $report = $this->builder->build($companyId, $filter);
        } catch (InvalidSalesPlanException $e) {
            $view['error'] = $e->getMessage();

            return $this->render('marketplace_sales_plan/report.html.twig', $view, new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
        }

        if ('xlsx' === $request->query->get('format')) {
            return $this->xlsx($report, $filter);
        }

        $view['filter'] = $filter;
        $view['skuOptions'] = $this->pages->skuOptions($companyId, $filter);
        $view['report'] = $report;
        $view['rows'] = $report->rows;
        if ('listings' === $filter->view) {
            $pager = new Pagerfanta(new ArrayAdapter($report->rows));
            $pager->setMaxPerPage(self::PER_PAGE);
            $pager->setCurrentPage(min(max(1, $request->query->getInt('page', 1)), max(1, $pager->getNbPages())));
            $view['pager'] = $pager;
            $view['rows'] = $pager->getCurrentPageResults();
        }

        return $this->render('marketplace_sales_plan/report.html.twig', $view);
    }

    private function xlsx(SalesPlanFactReport $report, SalesPlanFactFilter $filter): Response
    {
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

<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Controller;

use App\Company\Security\ModuleAccess;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFactFilter;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanPageFilter;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanPageRow;
use App\MarketplaceSalesPlan\Application\Service\SalesPlanBaseMonth;
use App\MarketplaceSalesPlan\Application\Service\SalesPlanFactBuilder;
use App\MarketplaceSalesPlan\Application\Service\SalesPlanPageBuilder;
use App\MarketplaceSalesPlan\Domain\SalesFigures;
use App\MarketplaceSalesPlan\Exception\InvalidSalesPlanException;
use App\Shared\Service\ActiveCompanyService;
use Pagerfanta\Adapter\ArrayAdapter;
use Pagerfanta\Pagerfanta;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Вкладка «План»: план месяца по листингам, заполнение месяца, выгрузка и загрузка файла по дням.
 * `?edit=<листинг>` открывает боковую панель строки: месяц целиком и дни с планом и фактом. Листинг ищется
 * только среди строк компании под фильтром: чужой или неизвестный — панели нет. `&base=ГГГГ-ММ` подставляет в
 * поля месяца панели факт месяца-основы ({@see SalesPlanBaseMonth}), ничего не записывая.
 */
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
final class SalesPlanPlanController extends AbstractController
{
    public const int PER_PAGE = 50;

    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SalesPlanPageBuilder $pages,
        private readonly SalesPlanFactBuilder $facts,
        private readonly SalesPlanBaseMonth $baseMonth,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/marketplace/sales-plan/plan', name: 'marketplace_sales_plan_plan', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $today = $this->clock->now();
        $view = [
            'activeTab' => 'plan',
            'filter' => new SalesPlanPageFilter($today->format('Y-m')),
            'pager' => null,
            'total' => new SalesFigures(),
            'rowsCount' => 0,
            'tags' => $this->pages->tags($companyId),
            'error' => null,
            'panel' => null,
        ];

        try {
            $filter = SalesPlanPageFilter::fromQuery($request->query->all(), $today);
            $rows = $this->pages->rows($companyId, $filter);
            $pager = new Pagerfanta(new ArrayAdapter($rows));
            $pager->setMaxPerPage(self::PER_PAGE);
            $page = max(1, $request->query->getInt('page', 1));
            $pager->setCurrentPage(min($page, max(1, $pager->getNbPages())));
            $view['filter'] = $filter;
            $view['pager'] = $pager;
            $view['rowsCount'] = \count($rows);
            $view['total'] = array_reduce($rows, static fn (SalesFigures $sum, SalesPlanPageRow $row): SalesFigures => $sum->add($row->plan), new SalesFigures());
            $edit = strtolower($request->query->getString('edit'));
            foreach ('' === $edit ? [] : $rows as $row) {
                if (strtolower($row->listingId) === $edit) {
                    $days = $this->facts->build($companyId, new SalesPlanFactFilter($filter->firstDay(), $filter->lastDay(), listingId: $row->listingId));
                    $view['panel'] = [
                        'row' => $row,
                        'days' => $days->rows,
                        'bases' => $this->baseMonth->choices($filter),
                        'base' => $this->baseMonth->suggest($companyId, $row, $filter, $request->query->getString('base')),
                    ];
                }
            }
        } catch (InvalidSalesPlanException $e) {
            $view['error'] = $e->getMessage();

            return $this->render('marketplace_sales_plan/plan.html.twig', $view, new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
        }

        return $this->render('marketplace_sales_plan/plan.html.twig', $view);
    }
}

<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Controller;

use App\Company\Security\ModuleAccess;
use App\MarketplaceSalesPlan\Application\DTO\FillSalesPlanMonthCommand;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanPageFilter;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanPageRow;
use App\MarketplaceSalesPlan\Application\FillSalesPlanMonthAction;
use App\MarketplaceSalesPlan\Application\Service\SalesPlanPageBuilder;
use App\MarketplaceSalesPlan\Domain\RubleAmount;
use App\MarketplaceSalesPlan\Domain\SalesPlanCell;
use App\MarketplaceSalesPlan\Exception\InvalidSalesPlanException;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * «Заполнить месяц»: отмеченные листинги или все листинги фильтра получают одинаковые продажи за месяц,
 * чек и себестоимость единицы (пусто — цена листинга). Возврат — на вкладку «План» с тем же фильтром.
 */
#[IsGranted(ModuleAccess::MARKETPLACE_WRITE)]
final class SalesPlanFillController extends AbstractController
{
    public const string CSRF_ID = 'msp_plan_fill';

    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SalesPlanPageBuilder $pages,
        private readonly FillSalesPlanMonthAction $fill,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/marketplace/sales-plan/plan/fill', name: 'marketplace_sales_plan_fill', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        if (!$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_token', ''))) {
            throw $this->createAccessDeniedException('Недействительный CSRF-токен');
        }
        $input = $request->request->all();

        try {
            $filter = SalesPlanPageFilter::fromQuery($input, $this->clock->now());
        } catch (InvalidSalesPlanException $e) {
            $this->addFlash('danger', $e->getMessage());

            return $this->redirectToRoute('marketplace_sales_plan_plan');
        }

        try {
            $listingIds = '1' === $request->request->getString('all')
                ? array_map(static fn (SalesPlanPageRow $row): string => $row->listingId, $this->pages->rows($companyId, $filter))
                : array_values(array_filter($request->request->all('listingIds'), \is_string(...)));
            if ([] === $listingIds) {
                throw new InvalidSalesPlanException('Отметьте листинги или выберите «Все листинги по фильтру».');
            }
            $qty = $request->request->getString('qty');
            if (!ctype_digit($qty) || \strlen($qty) > 6 || (int) $qty > SalesPlanCell::MAX_QTY) {
                throw new InvalidSalesPlanException('Продажи за месяц — целое число от 0.');
            }
            $check = RubleAmount::parse($request->request->getString('check'))
                ?? throw new InvalidSalesPlanException('Средний чек — число от 0 до 10 млн ₽, не больше двух знаков после запятой.');
            $costInput = trim($request->request->getString('cost'));
            $cost = '' === $costInput ? null : (RubleAmount::parse($costInput)
                ?? throw new InvalidSalesPlanException('Себестоимость — число от 0 до 10 млн ₽ или пусто (цена листинга).'));

            $cells = ($this->fill)(new FillSalesPlanMonthCommand($companyId, $listingIds, $filter->month, (int) $qty, $check, $cost));
            $this->addFlash('success', sprintf('План на %s записан: листингов %d, записей «листинг × день» %d.', $filter->monthLabel(), \count(array_unique($listingIds)), $cells));
        } catch (InvalidSalesPlanException $e) {
            $this->addFlash('danger', $e->getMessage());
        }

        return $this->redirectToRoute('marketplace_sales_plan_plan', $filter->toQuery());
    }
}

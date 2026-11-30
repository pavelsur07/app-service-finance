<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Controller;

use App\Company\Security\ModuleAccess;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFileRow;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanPageFilter;
use App\MarketplaceSalesPlan\Application\ImportSalesPlanAction;
use App\MarketplaceSalesPlan\Exception\InvalidSalesPlanException;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * «Сохранить дни» боковой панели «План»: дни месяца одного листинга идут тем же путём, что строки файла
 * плана, — предпросмотр, затем применение с его отпечатком (блокировка плана компании, проверки). Пусто или
 * 0 — день убрать; чек и себестоимость единицы — одни на месяц. Дни вне месяца фильтра не трогаются.
 */
#[IsGranted(ModuleAccess::MARKETPLACE_WRITE)]
final class SalesPlanDaysController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly ImportSalesPlanAction $import,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/marketplace/sales-plan/plan/days', name: 'marketplace_sales_plan_days', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        if (!$this->isCsrfTokenValid(SalesPlanFillController::CSRF_ID, (string) $request->request->get('_token', ''))) {
            throw $this->createAccessDeniedException('Недействительный CSRF-токен');
        }
        $listingId = $request->request->getString('listingId');

        try {
            $filter = SalesPlanPageFilter::fromQuery($request->request->all(), $this->clock->now());
        } catch (InvalidSalesPlanException $e) {
            $this->addFlash('danger', $e->getMessage());

            return $this->redirectToRoute('marketplace_sales_plan_plan');
        }

        $rows = [];
        foreach ($request->request->all('days') as $date => $qty) {
            if (str_starts_with((string) $date, $filter->month.'-')) {
                $qty = \is_string($qty) ? trim($qty) : '-';
                $rows[] = new SalesPlanFileRow((int) substr((string) $date, 8), $listingId, (string) $date, '' === $qty ? '0' : $qty, $request->request->getString('check'), $request->request->getString('cost'));
            }
        }

        try {
            $preview = ($this->import)($companyId, $rows);
            if ([] !== $preview->errors) {
                $errors = array_map(static fn (array $error): string => sprintf('%02d.%s — %s', $error['row'], substr($filter->month, 5), $error['message']), \array_slice($preview->errors, 0, 3));
                throw new InvalidSalesPlanException('План не записан: '.implode(' ', $errors));
            }
            $result = $preview->isEmpty() ? $preview : ($this->import)($companyId, $rows, $preview->fingerprint);
            $this->addFlash('success', $result->isEmpty()
                ? 'Изменений нет: дни уже совпадают с планом.'
                : sprintf('План на %s сохранён: новых дней %d, изменённых %d, удалённых %d.', $filter->monthLabel(), $result->count('new'), $result->count('changed'), $result->count('deleted')));
        } catch (\DomainException $e) {
            // InvalidSalesPlanException и устаревший предпросмотр (план поменяли между проверкой и записью).
            $this->addFlash('danger', $e->getMessage());

            return $this->redirectToRoute('marketplace_sales_plan_plan', $filter->toQuery() + ['edit' => $listingId]);
        }

        return $this->redirectToRoute('marketplace_sales_plan_plan', $filter->toQuery());
    }
}

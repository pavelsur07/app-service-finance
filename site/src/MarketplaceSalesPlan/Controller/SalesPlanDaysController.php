<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Controller;

use App\Company\Security\ModuleAccess;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFileRow;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanPageFilter;
use App\MarketplaceSalesPlan\Application\ImportSalesPlanAction;
use App\MarketplaceSalesPlan\Domain\RubleAmount;
use App\MarketplaceSalesPlan\Exception\InvalidSalesPlanException;
use App\MarketplaceSalesPlan\Exception\SalesPlanImportOutdatedException;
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
 * 0 — день убрать. Дни вне месяца фильтра не трогаются.
 *
 * Форма несёт показанное (`was[день]`, `wasQty`, `wasCheck`, `wasCost`): пишутся только дни с другим количеством, а
 * при новом чеке или себестоимости — все дни (цена — одна на месяц). День, который успели изменить в другом
 * месте (файлом, другой вкладкой), не перезаписывается: ничего не пишется, панель надо открыть заново.
 * Изменённые продажи месяца (вручную или «Подставить» по месяцу-основе) эта кнопка не пишет и отказывает: их
 * раскладывает «Разложить по дням», иначе Enter записал бы новый чек при старых штуках.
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

        $check = $request->request->getString('check');
        $cost = $request->request->getString('cost');
        $newPrice = RubleAmount::parse($check) !== RubleAmount::parse($request->request->getString('wasCheck'))
            || RubleAmount::parse($cost) !== RubleAmount::parse($request->request->getString('wasCost'));
        $was = $request->request->all('was');
        $rows = [];
        foreach ($request->request->all('days') as $date => $qty) {
            $date = (string) $date;
            $qty = self::qty($qty);
            if (str_starts_with($date, $filter->month.'-') && ($newPrice || $qty !== self::qty($was[$date] ?? ''))) {
                $rows[] = new SalesPlanFileRow((int) substr($date, 8), $listingId, $date, $qty, $check, $cost);
            }
        }

        try {
            if (self::qty($request->request->getString('qty')) !== self::qty($request->request->getString('wasQty'))) {
                throw new InvalidSalesPlanException('План не записан: продажи за месяц изменены — их записывает «Разложить по дням».');
            }
            $preview = ($this->import)($companyId, $rows);
            if ([] !== $preview->errors) {
                $errors = array_map(static fn (array $error): string => sprintf('%02d.%s — %s', $error['row'], substr($filter->month, 5), $error['message']), \array_slice($preview->errors, 0, 3));
                throw new InvalidSalesPlanException('План не записан: '.implode(' ', $errors));
            }
            foreach ($preview->changes as $change) {
                if ((string) ($change['oldQty'] ?? 0) !== self::qty($was[$change['date']] ?? '')) {
                    throw new InvalidSalesPlanException(sprintf('План не записан: план изменился, пока панель была открыта (день %s). Откройте её заново.', (new \DateTimeImmutable($change['date']))->format('d.m')));
                }
            }
            $result = $preview->isEmpty() ? $preview : ($this->import)($companyId, $rows, $preview->fingerprint);
            $this->addFlash('success', $result->isEmpty()
                ? 'Изменений по дням нет. Месяц целиком раскладывает кнопка «Разложить по дням».'
                : sprintf('План на %s сохранён: новых дней %d, изменённых %d, удалённых %d.', $filter->monthLabel(), $result->count('new'), $result->count('changed'), $result->count('deleted')));
        } catch (InvalidSalesPlanException|SalesPlanImportOutdatedException $e) {
            $this->addFlash('danger', $e instanceof SalesPlanImportOutdatedException ? 'План не записан: план изменился во время сохранения. Откройте панель заново.' : $e->getMessage());

            return $this->redirectToRoute('marketplace_sales_plan_plan', $filter->toQuery() + ['edit' => $listingId]);
        }

        return $this->redirectToRoute('marketplace_sales_plan_plan', $filter->toQuery());
    }

    /**
     * Количество из поля: пусто — 0, ведущие нули не в счёт; не число — как есть (ошибку покажет предпросмотр).
     */
    private static function qty(mixed $value): string
    {
        $value = \is_string($value) ? trim($value) : '-';

        return match (true) {
            '' === $value => '0',
            ctype_digit($value) && \strlen($value) <= 6 => (string) (int) $value,
            default => $value,
        };
    }
}

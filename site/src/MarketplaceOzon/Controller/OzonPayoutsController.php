<?php

declare(strict_types=1);

namespace App\MarketplaceOzon\Controller;

use App\Company\Security\ModuleAccess;
use App\Marketplace\Facade\MarketplaceFacade;
use App\MarketplaceOzon\Application\DTO\OzonCabinetOnDate;
use App\MarketplaceOzon\Application\Service\OzonPayoutsQuery;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * «Выплаты Ozon»: долг Ozon по кабинетам на конец выбранного дня (`?date=`, по умолчанию вчера) и выплаты за
 * WINDOW_DAYS по этот день (`docs/tasks/ozon-finance-balance`).
 */
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
final class OzonPayoutsController extends AbstractController
{
    public const WINDOW_DAYS = 90;

    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly OzonPayoutsQuery $payouts,
        private readonly MarketplaceFacade $marketplace,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/marketplace/ozon/payouts', name: 'marketplace_ozon_payouts', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $yesterday = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Moscow'))->setTime(0, 0)->modify('-1 day');
        $raw = $request->query->getString('date');
        $raw = '' === $raw ? $yesterday->format('Y-m-d') : $raw;
        // день как ключ периода (`YYYY-MM-DD`), в зоне по умолчанию — как даты дней в `OzonPayoutHistory`
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
        $view = ['date' => $raw, 'maxDate' => $yesterday->format('Y-m-d'), 'windowDays' => self::WINDOW_DAYS, 'cabinets' => [], 'labels' => [], 'selectedDate' => null, 'dateError' => null];
        if (false === $date || $date->format('Y-m-d') !== $raw) {
            return $this->render('marketplace_ozon/payouts.html.twig', ['dateError' => 'Дата — в формате ГГГГ-ММ-ДД.'] + $view, new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
        }
        $cabinets = $this->payouts->onDate($companyId, $date, self::WINDOW_DAYS);

        return $this->render('marketplace_ozon/payouts.html.twig', [
            'cabinets' => $cabinets,
            'labels' => $this->marketplace->getConnectionLabels($companyId, array_map(static fn (OzonCabinetOnDate $c): string => $c->connectionRef, $cabinets)),
            'selectedDate' => $date,
        ] + $view);
    }
}

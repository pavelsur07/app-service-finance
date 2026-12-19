<?php

declare(strict_types=1);

namespace App\MarketplaceOzon\Controller;

use App\Company\Security\ModuleAccess;
use App\Marketplace\Facade\MarketplaceFacade;
use App\MarketplaceOzon\Application\DTO\OzonCabinetPayouts;
use App\MarketplaceOzon\Application\Service\OzonPayoutsQuery;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** «Выплаты Ozon»: долг Ozon по кабинетам и выплаты за WINDOW_DAYS до вчера (`docs/tasks/ozon-finance-balance`). */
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
    public function __invoke(): Response
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $today = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Moscow'))->setTime(0, 0);
        $cabinets = $this->payouts->forCompany($companyId, $today->modify(sprintf('-%d days', self::WINDOW_DAYS)), $today->modify('-1 day'));

        return $this->render('marketplace_ozon/payouts.html.twig', [
            'cabinets' => $cabinets,
            'labels' => $this->marketplace->getConnectionLabels($companyId, array_map(static fn (OzonCabinetPayouts $c): string => $c->connectionRef, $cabinets)),
            'today' => $today,
            'window_days' => self::WINDOW_DAYS,
        ]);
    }
}

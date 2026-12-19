<?php

declare(strict_types=1);

namespace App\MarketplaceWb\Controller;

use App\Company\Security\ModuleAccess;
use App\Marketplace\Facade\MarketplaceFacade;
use App\MarketplaceWb\Application\DTO\WbCabinetBalance;
use App\MarketplaceWb\Application\Service\WbBalanceQuery;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** «Баланс WB»: баланс продавца по кабинетам и его снимки за WINDOW_DAYS по сегодня (`docs/tasks/wb-finance-balance`). */
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
final class WbBalanceController extends AbstractController
{
    public const WINDOW_DAYS = 30;

    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly WbBalanceQuery $balances,
        private readonly MarketplaceFacade $marketplace,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/marketplace/wb/balance', name: 'marketplace_wb_balance', methods: ['GET'])]
    public function __invoke(): Response
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $today = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Moscow'))->setTime(0, 0);
        $cabinets = $this->balances->forCompany($companyId, $today->modify(sprintf('-%d days', self::WINDOW_DAYS - 1)), $today);

        return $this->render('marketplace_wb/balance.html.twig', [
            'cabinets' => $cabinets,
            'labels' => $this->marketplace->getConnectionLabels($companyId, array_map(static fn (WbCabinetBalance $c): string => $c->connectionRef, $cabinets)),
            'window_days' => self::WINDOW_DAYS,
        ]);
    }
}

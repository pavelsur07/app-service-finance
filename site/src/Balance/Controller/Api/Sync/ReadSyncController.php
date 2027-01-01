<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Sync;

use App\Balance\Application\BalanceSync;
use App\Balance\Application\CashPostingSettings;
use App\Balance\Application\SyncOverview;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Balance\Security\BalanceAccess;
use App\Cash\Facade\CashFacade;
use App\Company\Security\ModuleAccess;
use App\MoySklad\Facade\MoySkladFacade;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/sync', name: 'api_balance_sync', methods: ['GET'])]
final readonly class ReadSyncController
{
    public function __construct(private ActiveCompanyService $activeCompany, private BalanceAccess $access, private BalanceSync $sync, private Security $security, private MoySkladFacade $stores, private LedgerQuery $query, private SyncOverview $overview, private CashFacade $cash)
    {
    }

    #[OA\Get(summary: 'Обзор синхронизации', tags: ['Balance'])]
    #[OA\Response(response: 200, description: 'Обзор синхронизации')]
    public function __invoke(Request $request): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $this->access->actor($companyId, 'manage');

        $today = CashPostingSettings::today();
        $date = $request->query->getString('date', $today);
        LedgerQuery::date($date);
        if (!($this->query->book($companyId)['initialized'] ?? false)) {
            return new JsonResponse(['initialized' => false]);
        }
        $readStores = $this->security->isGranted(ModuleAccess::MARKETPLACE_READ);
        $writeStores = $readStores && $this->security->isGranted(ModuleAccess::MARKETPLACE_WRITE);
        $summary = $this->overview->forDate($companyId, $date, $readStores);
        $cash = $summary['cash'];
        $items = [];
        foreach ($cash['items'] as $item) {
            $items[] = ['payment' => self::payment($item->payment)] + (array) $item + ['url' => '/balance/cash?source='.$item->source, 'paymentUrl' => $item->payment?->transaction ? '/finance/cash-transactions/'.$item->payment->transaction : null];
        }
        $cash['items'] = $items;
        $results = $this->sync->history($companyId);
        $payments = $results ? $this->cash->balanceSourceSummaries($companyId, array_column($results, 'source')) : [];
        $history = [];
        foreach ($results as $row) {
            $history[] = $row + ['date' => $row['created_at'], 'payment' => self::payment($payments[$row['source']] ?? null)];
        }
        if ($readStores) {
            array_push($history, ...$this->stores->balanceHistory($companyId));
        }
        usort($history, static fn (array $a, array $b): int => strcmp($b['created_at'], $a['created_at']));

        return new JsonResponse(compact('cash', 'history', 'date', 'today', 'readStores', 'writeStores') + ['initialized' => true] + $summary, headers: ['Cache-Control' => 'private,no-store']);
    }

    /** @return array{description:?string,amount:string,currency:string,digits:int,symbol:string}|null */
    private static function payment(?\App\Cash\Application\DTO\BalanceSourceSummary $payment): ?array
    {
        if (null === $payment?->transaction) {
            return null;
        }
        $currency = $payment->currency;

        return ['description' => $payment->description, 'amount' => \App\Balance\Domain\Policy\LedgerAmount::signedMinor($payment->amount, $currency), 'currency' => $currency, 'digits' => \Symfony\Component\Intl\Currencies::getFractionDigits($currency), 'symbol' => \Symfony\Component\Intl\Currencies::getSymbol($currency, 'ru')];
    }
}

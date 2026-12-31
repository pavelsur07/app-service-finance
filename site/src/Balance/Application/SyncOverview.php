<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Application\DTO\CashSyncItem;
use App\MoySklad\Application\DTO\StoreSync;
use App\MoySklad\Facade\MoySkladFacade;

/**
 * @phpstan-type Summary array{cash:array{enabled:bool,counts:array<string,int>,items:list<CashSyncItem>},stores:list<StoreSync>,pending:int,issues:int,oldSnapshots:int,connected:bool,checked:string}
 */
final readonly class SyncOverview
{
    public function __construct(private BalanceSync $sync, private MoySkladFacade $stores)
    {
    }

    /**
     * @return Summary
     */
    public function forDate(string $companyId, string $date, bool $readStores): array
    {
        $cash = $this->sync->cash($companyId, $date);
        $stores = $readStores ? $this->stores->balanceSync($companyId, $date) : [];
        $connected = $cash['enabled'];
        $pending = $cash['counts']['queued'] + $cash['counts']['processing'];
        $issues = $cash['counts']['setup'] + $cash['counts']['error'];
        $oldSnapshots = 0;
        foreach ($stores as $store) {
            if ('off' === $store->status) {
                continue;
            }
            $connected = true;
            if (in_array($store->status, ['processing', 'queued'], true)) {
                ++$pending;
            } elseif ('posted' !== $store->status) {
                ++$issues;
            } elseif ($store->date !== $date) {
                ++$oldSnapshots;
            }
        }
        $checked = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Moscow')))->format('H:i:s');

        return compact('cash', 'stores', 'pending', 'issues', 'oldSnapshots', 'connected', 'checked');
    }
}

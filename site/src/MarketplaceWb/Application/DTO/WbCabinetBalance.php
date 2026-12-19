<?php

declare(strict_types=1);

namespace App\MarketplaceWb\Application\DTO;

/** Снимки баланса кабинета WB, новые сверху: первый — текущий баланс. */
final readonly class WbCabinetBalance
{
    /**
     * @param non-empty-list<WbBalanceSnapshot> $snapshots
     */
    public function __construct(
        public string $connectionRef,
        public array $snapshots,
    ) {
    }

    public function latest(): WbBalanceSnapshot
    {
        return $this->snapshots[0];
    }
}

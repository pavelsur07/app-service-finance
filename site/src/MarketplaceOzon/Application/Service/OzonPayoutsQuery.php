<?php

declare(strict_types=1);

namespace App\MarketplaceOzon\Application\Service;

use App\MarketplaceOzon\Application\DTO\OzonCabinetPayouts;
use App\MarketplaceOzon\Domain\OzonPayoutHistory;
use App\MarketplaceRawFacts\Facade\MarketplaceRawFactsFacadeInterface;

/** Расчёты с Ozon по кабинетам компании за окно дней (экран «Выплаты Ozon»). Только чтение. */
final readonly class OzonPayoutsQuery
{
    public const RESOURCE = 'ozon.finance.balance';

    public function __construct(
        private MarketplaceRawFactsFacadeInterface $facts,
    ) {
    }

    /**
     * @return list<OzonCabinetPayouts>
     */
    public function forCompany(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $days = [];
        foreach ($this->facts->activeFactsInRange($companyId, self::RESOURCE, $from->format('Y-m-d'), $to->format('Y-m-d')) as $fact) {
            $days[$fact->connectionRef][$fact->periodKey] = $fact->payload;
        }
        $cabinets = [];
        foreach ($days as $connectionRef => $byDay) {
            $cabinet = OzonPayoutHistory::build((string) $connectionRef, $byDay);
            if (null !== $cabinet) {
                $cabinets[] = $cabinet;
            }
        }

        return $cabinets;
    }
}

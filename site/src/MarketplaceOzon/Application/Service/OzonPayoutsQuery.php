<?php

declare(strict_types=1);

namespace App\MarketplaceOzon\Application\Service;

use App\MarketplaceOzon\Application\DTO\OzonCabinetOnDate;
use App\MarketplaceRawFacts\Facade\MarketplaceRawFactsFacadeInterface;

/** Расчёты с Ozon по кабинетам компании на выбранную дату (экран «Выплаты Ozon»). Только чтение. */
final readonly class OzonPayoutsQuery
{
    public const RESOURCE = 'ozon.finance.balance';

    public function __construct(
        private MarketplaceRawFactsFacadeInterface $facts,
    ) {
    }

    /**
     * Все кабинеты с загруженным балансом; расчёты — по `$windowDays` дням, последний из которых `$date`,
     * и только если у кабинета есть остаток на конец `$date`.
     *
     * @return list<OzonCabinetOnDate>
     */
    public function onDate(string $companyId, \DateTimeImmutable $date, int $windowDays): array
    {
        $day = $date->format('Y-m-d');
        $loaded = [];
        foreach ($this->facts->periods(self::RESOURCE, $companyId) as $period) {
            $range = $loaded[$period->connectionRef] ?? [$period->periodKey, $period->periodKey];
            $loaded[$period->connectionRef] = [min($range[0], $period->periodKey), max($range[1], $period->periodKey)];
        }
        $days = [];
        foreach ($this->facts->activeFactsInRange($companyId, self::RESOURCE, $date->modify(sprintf('-%d days', $windowDays - 1))->format('Y-m-d'), $day) as $fact) {
            $days[$fact->connectionRef][$fact->periodKey] = $fact->payload;
        }
        $cabinets = [];
        foreach ($loaded as $connectionRef => [$first, $last]) {
            $connectionRef = (string) $connectionRef;
            $history = isset($days[$connectionRef][$day]) ? OzonPayoutHistory::build($connectionRef, $days[$connectionRef]) : null;
            // день без остатка разбор пропускает — тогда долг был бы на предыдущий день
            if (null !== $history && $history->asOf->format('Y-m-d') !== $day) {
                $history = null;
            }
            $cabinets[] = new OzonCabinetOnDate($connectionRef, new \DateTimeImmutable($first), new \DateTimeImmutable($last), $history);
        }

        return $cabinets;
    }
}

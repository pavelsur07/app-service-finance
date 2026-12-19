<?php

declare(strict_types=1);

namespace App\MarketplaceWb\Application\Service;

use App\MarketplaceRawFacts\Facade\MarketplaceRawFactsFacadeInterface;
use App\MarketplaceWb\Application\DTO\WbBalanceSnapshot;
use App\MarketplaceWb\Application\DTO\WbCabinetBalance;

/**
 * Снимки баланса WB по кабинетам компании за окно дней (экран «Баланс WB»). Только чтение.
 * Истории и дат выплат WB не отдаёт: снимок `/api/v1/account/balance` wb-fetcher берёт раз в сутки.
 */
final readonly class WbBalanceQuery
{
    public const RESOURCE = 'wb.finance.balance';

    public function __construct(
        private MarketplaceRawFactsFacadeInterface $facts,
    ) {
    }

    /**
     * @return list<WbCabinetBalance>
     */
    public function forCompany(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $byCabinet = [];
        foreach ($this->facts->activeFactsInRange($companyId, self::RESOURCE, $from->format('Y-m-d'), $to->format('Y-m-d')) as $fact) {
            $snapshot = self::snapshot($fact->periodKey, $fact->payload);
            if (null !== $snapshot) {
                $byCabinet[$fact->connectionRef][$fact->periodKey] = $snapshot;
            }
        }
        $cabinets = [];
        foreach ($byCabinet as $connectionRef => $snapshots) {
            krsort($snapshots);
            $cabinets[] = new WbCabinetBalance((string) $connectionRef, array_values($snapshots));
        }

        return $cabinets;
    }

    /**
     * Страница `{"schema":"wb-balance-v1","fetched_at","balance":{currency,current,for_withdraw}}`; без числового
     * `current` или момента снимка — null. Суммы WB — рубли числом или строкой; в копейки — округлением.
     *
     * @param array<string, mixed> $payload
     */
    public static function snapshot(string $periodKey, array $payload): ?WbBalanceSnapshot
    {
        $balance = $payload['balance'] ?? null;
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $periodKey);
        $fetchedAt = \is_string($payload['fetched_at'] ?? null) ? date_create_immutable($payload['fetched_at']) : false;
        if (!\is_array($balance) || false === $date || false === $fetchedAt) {
            return null;
        }
        $current = self::minor($balance['current'] ?? null);
        if (null === $current) {
            return null;
        }
        $currency = \is_string($balance['currency'] ?? null) && '' !== $balance['currency'] ? $balance['currency'] : 'RUB';

        return new WbBalanceSnapshot($date, $fetchedAt, $current, self::minor($balance['for_withdraw'] ?? null), $currency);
    }

    private static function minor(mixed $value): ?int
    {
        return is_numeric($value) ? (int) round((float) $value * 100) : null;
    }
}

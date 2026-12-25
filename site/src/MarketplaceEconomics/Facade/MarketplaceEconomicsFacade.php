<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Facade;

use App\MarketplaceEconomics\Application\DTO\DirectSelfBuyout;
use App\MarketplaceEconomics\Application\DTO\EconomicsCostPrice;
use App\MarketplaceEconomics\Application\DTO\EconomicsDaySum;
use App\MarketplaceEconomics\Domain\DayEconomicsCalculator;
use App\MarketplaceEconomics\Domain\EconomicsLevel;
use App\MarketplaceEconomics\Infrastructure\Query\SkuEconomicsQuery;
use Doctrine\DBAL\Connection;

final readonly class MarketplaceEconomicsFacade implements MarketplaceEconomicsFacadeInterface
{
    public function __construct(private Connection $connection, private SkuEconomicsQuery $sku)
    {
    }

    public function daySums(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $outOfCanon = EconomicsLevel::OUT_OF_CANON_SQL;
        $selfBuyout = DayEconomicsCalculator::SELF_BUYOUT_KEYS_SQL;

        return array_map(static fn (array $r): EconomicsDaySum => new EconomicsDaySum(
            (string) $r['connection_ref'],
            (string) $r['operation_date'],
            (int) $r['lines_minor'],
            (int) $r['unallocated_minor'],
            (int) $r['costs_minor'],
        ), $this->connection->fetchAllAssociative(
            "SELECT d.connection_ref, d.operation_date, d.unallocated_minor,
                    COALESCE(SUM(l.amount_minor) FILTER (WHERE l.level NOT IN $outOfCanon), 0)::bigint AS lines_minor,
                    COALESCE(SUM(-l.amount_minor) FILTER (WHERE l.amount_minor < 0 AND l.level NOT IN $outOfCanon
                        AND (l.allocation_key IS NULL OR l.allocation_key NOT IN $selfBuyout)), 0)::bigint AS costs_minor
             FROM me_day d
             LEFT JOIN me_day_line l ON l.company_id = d.company_id AND l.channel = d.channel AND l.connection_ref = d.connection_ref AND l.operation_date = d.operation_date
             WHERE d.company_id = :company AND d.operation_date BETWEEN :from AND :to
             GROUP BY d.connection_ref, d.operation_date, d.unallocated_minor ORDER BY d.connection_ref, d.operation_date",
            ['company' => $companyId, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')],
        ));
    }

    public function costPrice(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, ?string $channel = null): EconomicsCostPrice
    {
        $params = ['company' => $companyId, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')];
        $filter = '';
        if (null !== $channel) {
            $filter = ' AND channel = :channel';
            $params['channel'] = $channel;
        }
        $row = $this->connection->fetchAssociative(
            'SELECT COALESCE(SUM(cost_price_minor), 0)::bigint AS amount, COUNT(*) FILTER (WHERE without_cost_price > 0) AS days_without,
                    (SELECT COALESCE(SUM(amount_minor), 0)::bigint FROM me_day_line
                     WHERE company_id = :company AND operation_date BETWEEN :from AND :to'.$filter.'
                       AND level = :level AND measure = :returns) AS returns
             FROM me_day WHERE company_id = :company AND operation_date BETWEEN :from AND :to'.$filter,
            $params + ['level' => EconomicsLevel::COST_PRICE->value, 'returns' => DayEconomicsCalculator::COST_PRICE_RETURN],
        );

        return new EconomicsCostPrice((int) ($row['amount'] ?? 0), (int) ($row['days_without'] ?? 0), (int) ($row['returns'] ?? 0));
    }

    /**
     * @param array<string, int> $vatRates
     *
     * @return array<string, array<string, DirectSelfBuyout>> listingId => дата => прямой перенос без разнесения общих расходов
     */
    public function directSelfBuyouts(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, ?string $channel, array $vatRates): array
    {
        return $this->sku->directSelfBuyouts($companyId, $from, $to, $channel, $vatRates);
    }
}

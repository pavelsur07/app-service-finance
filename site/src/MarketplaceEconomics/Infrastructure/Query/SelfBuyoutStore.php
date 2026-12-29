<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Infrastructure\Query;

use App\MarketplaceEconomics\Application\DTO\SelfBuyoutInput;
use App\MarketplaceEconomics\Application\DTO\SelfBuyoutRow;
use App\MarketplaceEconomics\Application\DTO\SelfBuyoutState;
use App\MarketplaceEconomics\Application\DTO\SelfBuyoutTotals;
use App\MarketplaceEconomics\Domain\DayEconomicsCalculator;
use App\MarketplaceEconomics\Domain\EconomicsLevel;
use App\MarketplaceEconomics\Domain\SelfBuyoutMark;
use App\MarketplaceEconomics\Domain\SelfBuyoutPurpose;
use App\MarketplaceOperations\Enum\OperationKind;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Clock\ClockInterface;

/**
 * Отметки самовыкупа `me_self_buyout` через DBAL. Транзакцией владеет вызывающий Action.
 */
final readonly class SelfBuyoutStore
{
    private const CHUNK = 500;
    private const STATE_COLUMNS = 'id::text AS id, listing_id::text AS listing_id, buyout_date::text AS buyout_date, quantity, agent_fee_minor, goods_returned, sale_price_minor, purpose';
    /** Строки витрины своей цели: у отметок обеих целей за день суммы раздельные. */
    private const OWN_LINES = "l.allocation_key = CASE s.purpose WHEN 'goods_return' THEN 'self_buyout_return' ELSE 'self_buyout' END";

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Отметки дня для листингов с продажами.
     *
     * @param list<string> $listingIds
     *
     * @return array<string, list<SelfBuyoutMark>> listingId => отметки по возрастанию цены
     */
    public function forDay(string $companyId, string $date, array $listingIds): array
    {
        if ([] === $listingIds) {
            return [];
        }
        $marks = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT listing_id::text AS listing_id, quantity, agent_fee_minor, goods_returned, sale_price_minor, purpose FROM me_self_buyout
             WHERE company_id = :company AND buyout_date = :date AND listing_id IN (:listings) ORDER BY listing_id, sale_price_minor, purpose DESC',
            ['company' => $companyId, 'date' => $date, 'listings' => $listingIds],
            ['listings' => ArrayParameterType::STRING],
        ) as $row) {
            $marks[(string) $row['listing_id']][] = new SelfBuyoutMark((string) $row['listing_id'], (int) $row['quantity'], (int) $row['agent_fee_minor'], (bool) $row['goods_returned'], self::price($row), self::purpose($row));
        }

        return $marks;
    }

    /**
     * Все отметки товаров и дней пакета под блокировкой строк (`FOR UPDATE` по ключу) — что заменяется и для журнала.
     *
     * @param list<SelfBuyoutInput> $inputs
     *
     * @return array<string, list<SelfBuyoutState>> `SelfBuyoutInput::dayKey()` => отметки товара за день
     */
    public function lockExisting(string $companyId, array $inputs): array
    {
        $found = $seen = [];
        foreach (array_chunk($inputs, self::CHUNK) as $chunk) {
            $pairs = $params = [];
            foreach ($chunk as $input) {
                if (isset($seen[$input->dayKey()])) {
                    continue;
                }
                $seen[$input->dayKey()] = true;
                $pairs[] = '(CAST(? AS uuid), CAST(? AS date))';
                array_push($params, $input->listingId, $input->date->format('Y-m-d'));
            }
            if ([] === $pairs) {
                continue;
            }
            foreach ($this->connection->fetchAllAssociative(
                'SELECT '.self::STATE_COLUMNS.' FROM me_self_buyout WHERE company_id = ? AND (listing_id, buyout_date) IN ('.implode(', ', $pairs).')
                 ORDER BY listing_id, buyout_date, sale_price_minor, purpose FOR UPDATE',
                [$companyId, ...$params],
            ) as $row) {
                $state = self::state($row);
                $found[$state->listingId.'|'.$state->date][] = $state;
            }
        }

        return $found;
    }

    /** Отметка компании под блокировкой строки; `null` — её нет. */
    public function lockOne(string $companyId, string $id): ?SelfBuyoutState
    {
        $row = $this->connection->fetchAssociative(
            'SELECT '.self::STATE_COLUMNS.' FROM me_self_buyout WHERE company_id = :company AND id = :id FOR UPDATE',
            ['company' => $companyId, 'id' => $id],
        );

        return false === $row ? null : self::state($row);
    }

    /** Сменить цену продажи и цель отметки — часть её ключа; строку уже держит `lockExisting`. */
    public function rekey(string $companyId, string $id, ?int $salePriceMinor, SelfBuyoutPurpose $purpose): void
    {
        $this->connection->executeStatement(
            'UPDATE me_self_buyout SET sale_price_minor = :price, purpose = :purpose WHERE company_id = :company AND id = :id',
            ['price' => $salePriceMinor, 'purpose' => $purpose->value, 'company' => $companyId, 'id' => $id],
        );
    }

    /**
     * Записать отметки: значение заменяет прежнее для листинга, дня, цены и цели, поэтому повтор пакета ничего не меняет.
     *
     * @param list<SelfBuyoutInput> $inputs цель определена
     *
     * @return array<string, string> `SelfBuyoutInput::key()` => id отметки
     */
    public function upsert(string $companyId, array $inputs, ?string $userId): array
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $ids = [];
        foreach (array_chunk($inputs, self::CHUNK) as $chunk) {
            $rows = $params = [];
            foreach ($chunk as $input) {
                $rows[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
                array_push($params, Uuid::uuid7()->toString(), $companyId, $input->listingId, $input->date->format('Y-m-d'),
                    $input->quantity, $input->agentFeeMinor, $input->goodsReturned ? 'true' : 'false', $now, $userId, $input->salePriceMinor, ($input->purpose ?? SelfBuyoutPurpose::PROMOTION)->value);
            }
            foreach ($this->connection->fetchAllAssociative(
                'INSERT INTO me_self_buyout (id, company_id, listing_id, buyout_date, quantity, agent_fee_minor, goods_returned, updated_at, updated_by, sale_price_minor, purpose)
                 VALUES '.implode(', ', $rows).'
                 ON CONFLICT (company_id, listing_id, buyout_date, sale_price_minor, purpose) DO UPDATE SET quantity = EXCLUDED.quantity,
                    agent_fee_minor = EXCLUDED.agent_fee_minor, goods_returned = EXCLUDED.goods_returned,
                    updated_at = EXCLUDED.updated_at, updated_by = EXCLUDED.updated_by
                 RETURNING id::text AS id, listing_id::text AS listing_id, buyout_date::text AS buyout_date, sale_price_minor, purpose',
                $params,
            ) as $row) {
                $ids[$row['listing_id'].'|'.$row['buyout_date'].'|'.self::price($row).'|'.$row['purpose']] = (string) $row['id'];
            }
        }

        return $ids;
    }

    /**
     * Отметки компании за период для списка под Pagerfanta, новые даты сверху: учтённые витриной штуки, выручка и
     * себестоимость товара за день (сумма его отметок той же цели; строк нет — NULL),
     * «день ждёт пересчёта» (версия правил дня витрины не текущая) и «день посчитан» (есть в витрине). Строку собирает {@see self::row()}.
     */
    public function listQuery(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, string $rulesVersion): QueryBuilder
    {
        return $this->connection->createQueryBuilder()
            ->select('s.id::text AS id', 's.listing_id::text AS listing_id', 's.buyout_date::text AS buyout_date', 's.quantity', 's.agent_fee_minor', 's.goods_returned', 's.sale_price_minor', 's.purpose',
                'COALESCE((SELECT SUM(l.quantity) FROM me_day_line l WHERE l.company_id = s.company_id AND l.operation_date = s.buyout_date
                    AND l.listing_id = s.listing_id AND l.measure = :measure AND l.level = :level AND '.self::OWN_LINES.'), 0) AS matched',
                '(SELECT -SUM(l.amount_minor) FROM me_day_line l WHERE l.company_id = s.company_id AND l.operation_date = s.buyout_date
                    AND l.listing_id = s.listing_id AND l.measure = :sale AND '.self::OWN_LINES.') AS revenue_minor',
                '(SELECT SUM(l.amount_minor) FROM me_day_line l WHERE l.company_id = s.company_id AND l.operation_date = s.buyout_date
                    AND l.listing_id = s.listing_id AND l.measure = :cost AND '.self::OWN_LINES.') AS cost_price_minor',
                'EXISTS (SELECT 1 FROM me_day d WHERE d.company_id = s.company_id AND d.operation_date = s.buyout_date AND d.rules_version <> :rules) AS pending',
                'EXISTS (SELECT 1 FROM me_day d WHERE d.company_id = s.company_id AND d.operation_date = s.buyout_date) AS counted')
            ->addSelect("CASE WHEN s.purpose = 'goods_return' AND s.sale_price_minor IS NOT NULL THEN (SELECT p.quantity FROM me_self_buyout p WHERE p.company_id = s.company_id AND p.listing_id = s.listing_id AND p.buyout_date = s.buyout_date AND p.sale_price_minor = s.sale_price_minor AND p.purpose = 'promotion') END AS taken_before")
            ->from('me_self_buyout', 's')
            ->where('s.company_id = :company')
            ->andWhere('s.buyout_date BETWEEN :from AND :to')
            ->orderBy('s.buyout_date', 'DESC')
            ->addOrderBy('s.listing_id')
            ->addOrderBy('s.sale_price_minor')
            ->addOrderBy('s.purpose')
            ->setParameters(['company' => $companyId, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'rules' => $rulesVersion,
                'measure' => DayEconomicsCalculator::SELF_BUYOUT, 'level' => EconomicsLevel::EXTERNAL->value,
                'sale' => OperationKind::SALE->value, 'cost' => DayEconomicsCalculator::COST_PRICE]);
    }

    /** Итог периода — по строкам витрины, которые вычитают отчёты, поэтому сходится с ними до копейки. */
    public function totals(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, string $rulesVersion): SelfBuyoutTotals
    {
        $row = $this->connection->fetchAssociative(
            'SELECT COALESCE(SUM(quantity) FILTER (WHERE measure = :measure AND level = :level), 0) AS quantity,
                    COALESCE(-SUM(amount_minor) FILTER (WHERE measure = :sale), 0) AS revenue,
                    COALESCE(SUM(amount_minor) FILTER (WHERE measure = :cost), 0) AS cost_price,
                    COALESCE(-SUM(quantity) FILTER (WHERE measure = :cost), 0) AS with_cost_price,
                    EXISTS (SELECT 1 FROM me_day d WHERE d.company_id = :company AND d.operation_date BETWEEN :from AND :to AND d.rules_version <> :rules) AS pending
             FROM me_day_line WHERE company_id = :company AND operation_date BETWEEN :from AND :to AND allocation_key IN '.DayEconomicsCalculator::SELF_BUYOUT_DIRECT_KEYS_SQL,
            ['company' => $companyId, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'rules' => $rulesVersion,
                'measure' => DayEconomicsCalculator::SELF_BUYOUT, 'level' => EconomicsLevel::EXTERNAL->value,
                'sale' => OperationKind::SALE->value, 'cost' => DayEconomicsCalculator::COST_PRICE],
        ) ?: ['quantity' => 0, 'revenue' => 0, 'cost_price' => 0, 'with_cost_price' => 0, 'pending' => false];

        return new SelfBuyoutTotals((int) $row['quantity'], (int) $row['revenue'], (int) $row['cost_price'], (int) $row['quantity'] - (int) $row['with_cost_price'], (bool) $row['pending']);
    }

    /** @param array<string, mixed> $row строка {@see self::listQuery()} */
    public static function row(array $row): SelfBuyoutRow
    {
        return new SelfBuyoutRow((string) $row['id'], (string) $row['listing_id'], (string) $row['buyout_date'], (int) $row['quantity'], (int) $row['matched'],
            (int) $row['agent_fee_minor'], (bool) $row['goods_returned'], (bool) $row['pending'], (bool) $row['counted'], self::price($row),
            revenueMinor: null === $row['revenue_minor'] ? null : (int) $row['revenue_minor'],
            costPriceReturnMinor: null === $row['cost_price_minor'] ? null : (int) $row['cost_price_minor'],
            purpose: self::purpose($row), takenBefore: (int) $row['taken_before']);
    }

    /** Дата отметки компании (Y-m-d); `null` — отметки нет. */
    public function dateOf(string $companyId, string $id): ?string
    {
        $date = $this->connection->fetchOne(
            'SELECT buyout_date::text FROM me_self_buyout WHERE company_id = :company AND id = :id',
            ['company' => $companyId, 'id' => $id],
        );

        return false === $date ? null : (string) $date;
    }

    /** @return array<string, list<?int>> `listingId|Y-m-d` => цены отметок за период, null — без цены */
    public function markedPrices(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $prices = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT listing_id::text AS listing_id, buyout_date::text AS buyout_date, sale_price_minor FROM me_self_buyout
             WHERE company_id = :company AND buyout_date BETWEEN :from AND :to',
            ['company' => $companyId, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')],
        ) as $row) {
            $prices[$row['listing_id'].'|'.$row['buyout_date']][] = self::price($row);
        }

        return $prices;
    }

    /** @param array<string, mixed> $row */
    private static function state(array $row): SelfBuyoutState
    {
        return new SelfBuyoutState((string) $row['id'], (string) $row['listing_id'], (string) $row['buyout_date'], (int) $row['quantity'], (int) $row['agent_fee_minor'], (bool) $row['goods_returned'], self::price($row), self::purpose($row));
    }

    /** @param array<string, mixed> $row */
    private static function purpose(array $row): SelfBuyoutPurpose
    {
        return SelfBuyoutPurpose::from((string) $row['purpose']);
    }

    /** @param array<string, mixed> $row */
    private static function price(array $row): ?int
    {
        return null === $row['sale_price_minor'] ? null : (int) $row['sale_price_minor'];
    }

    /** Удалить отметку компании; false — её уже нет. */
    public function delete(string $companyId, string $id): bool
    {
        return 1 === $this->connection->executeStatement(
            'DELETE FROM me_self_buyout WHERE company_id = :company AND id = :id',
            ['company' => $companyId, 'id' => $id],
        );
    }
}

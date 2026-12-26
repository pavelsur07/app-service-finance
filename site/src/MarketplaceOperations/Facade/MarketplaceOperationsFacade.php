<?php

declare(strict_types=1);

namespace App\MarketplaceOperations\Facade;

use App\MarketplaceOperations\Application\DTO\CanonDaySum;
use App\MarketplaceOperations\Application\DTO\CanonPlSum;
use App\MarketplaceOperations\Application\DTO\CheapSale;
use App\MarketplaceOperations\Application\DTO\DayOperations;
use App\MarketplaceOperations\Application\DTO\DayWindow;
use App\MarketplaceOperations\Application\DTO\OperationRecord;
use App\MarketplaceOperations\Enum\CascadeLevel;
use App\MarketplaceOperations\Enum\OperationKind;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Clock\ClockInterface;

/**
 * Единственная запись канона. Замена окна, а не дельта: удалить день кабинета, вставить
 * заново, отметить окно грязным — под `pg_advisory_xact_lock` дня, чтобы две замены одного
 * дня не смешали строки. Блокировка одна на вызов, поэтому порядок блокировок не нужен.
 */
final readonly class MarketplaceOperationsFacade implements MarketplaceOperationsFacadeInterface
{
    private const CHUNK = 500;

    private const COLUMNS = ['id', 'company_id', 'channel', 'connection_ref', 'operation_date', 'listing_id', 'source_type', 'kind', 'amount_minor', 'currency', 'quantity', 'source_refs', 'rules_version', 'allocation_key', 'created_at'];

    private const RECORD_COLUMNS = 'listing_id, kind, source_type, amount_minor, currency, quantity, source_refs';

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    public function replaceDay(DayOperations $day): int
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('MarketplaceOperations: replaceDay вызывается внутри транзакции вызывающего');
        }

        $date = $day->date->format('Y-m-d');
        $window = ['company' => $day->companyId, 'channel' => $day->channel, 'connection' => $day->connectionRef, 'date' => $date];
        $now = $this->clock->now()->format('Y-m-d H:i:s');

        $this->lockDay('mo:'.implode(':', $window));
        $this->connection->executeStatement(
            'DELETE FROM mo_operation WHERE company_id = :company AND channel = :channel AND connection_ref = :connection AND operation_date = :date',
            $window,
        );

        foreach (array_chunk($day->operations, self::CHUNK) as $chunk) {
            $rows = [];
            $params = [];
            foreach ($chunk as $operation) {
                $rows[] = '('.implode(', ', array_fill(0, \count(self::COLUMNS), '?')).')';
                array_push(
                    $params,
                    Uuid::uuid7()->toString(),
                    $day->companyId,
                    $day->channel,
                    $day->connectionRef,
                    $date,
                    $operation->listingId,
                    $operation->sourceType,
                    $operation->kind->value,
                    $operation->amount->amountMinor(),
                    $operation->amount->currency(),
                    $operation->quantity,
                    json_encode($operation->sourceRefs, \JSON_THROW_ON_ERROR),
                    $day->rulesVersion,
                    $operation->allocationKey,
                    $now,
                );
            }
            $this->connection->executeStatement(
                'INSERT INTO mo_operation ('.implode(', ', self::COLUMNS).') VALUES '.implode(', ', $rows),
                $params,
            );
        }

        $this->connection->executeStatement(
            'INSERT INTO mo_dirty_window (company_id, channel, connection_ref, operation_date, marked_at)
             VALUES (:company, :channel, :connection, :date, :now)
             ON CONFLICT (company_id, channel, connection_ref, operation_date) DO UPDATE SET marked_at = EXCLUDED.marked_at',
            $window + ['now' => $now],
        );

        return \count($day->operations);
    }

    public function dirtyDays(int $limit, ?\DateTimeImmutable $markedBefore = null): array
    {
        $params = ['limit' => max(1, $limit)];
        if (null !== $markedBefore) {
            $params['before'] = $markedBefore->format('Y-m-d H:i:s');
        }

        return $this->windows($this->connection->fetchAllAssociative(
            'SELECT company_id, channel, connection_ref, operation_date FROM mo_dirty_window'
            .(null === $markedBefore ? '' : ' WHERE marked_at < :before').' ORDER BY marked_at, operation_date LIMIT :limit',
            $params,
        ));
    }

    public function days(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->windows($this->connection->fetchAllAssociative(
            'SELECT DISTINCT company_id, channel, connection_ref, operation_date FROM mo_operation
             WHERE operation_date BETWEEN :from AND :to ORDER BY operation_date, company_id, channel, connection_ref',
            ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')],
        ));
    }

    public function daySums(string $channel, \DateTimeImmutable $from, \DateTimeImmutable $to, ?string $companyId = null): array
    {
        $info = array_values(array_map(static fn (OperationKind $k): string => $k->value, array_filter(OperationKind::cases(), static fn (OperationKind $k): bool => CascadeLevel::INFO === $k->level())));
        $params = ['channel' => $channel, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'info' => $info];
        $types = ['info' => ArrayParameterType::STRING];
        $company = '';
        if (null !== $companyId) {
            $company = ' AND company_id = :company';
            $params['company'] = $companyId;
        }

        return array_map(static fn (array $r): CanonDaySum => new CanonDaySum((string) $r['company_id'], (string) $r['connection_ref'], (string) $r['operation_date'], (int) $r['amount']), $this->connection->fetchAllAssociative(
            'SELECT company_id, connection_ref, operation_date, COALESCE(SUM(amount_minor) FILTER (WHERE kind NOT IN (:info)), 0) AS amount FROM mo_operation
             WHERE channel = :channel AND operation_date BETWEEN :from AND :to'.$company.'
             GROUP BY company_id, connection_ref, operation_date ORDER BY operation_date, company_id, connection_ref',
            $params,
            $types,
        ));
    }

    public function estimatedSums(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return array_map('intval', $this->connection->fetchAllKeyValue(
            'SELECT connection_ref, SUM(amount_minor) FROM mo_operation
             WHERE company_id = :company AND operation_date BETWEEN :from AND :to AND allocation_key = :key GROUP BY connection_ref',
            ['company' => $companyId, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'key' => self::ESTIMATE_ALLOCATION_KEY],
        ));
    }

    public function plSums(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, ?string $channel = null): array
    {
        $params = ['company' => $companyId, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')];
        $filter = '';
        if (null !== $channel) {
            $filter = ' AND channel = :channel';
            $params['channel'] = $channel;
        }

        return array_map(static fn (array $r): CanonPlSum => new CanonPlSum((string) $r['channel'], (string) $r['connection_ref'], (string) $r['operation_date'], OperationKind::from((string) $r['kind']), (string) $r['source_type'], (int) $r['amount']), $this->connection->fetchAllAssociative(
            'SELECT channel, connection_ref, operation_date, kind, source_type, SUM(amount_minor) AS amount FROM mo_operation
             WHERE company_id = :company AND operation_date BETWEEN :from AND :to'.$filter.'
             GROUP BY channel, connection_ref, operation_date, kind, source_type, (amount_minor < 0)
             ORDER BY operation_date, channel, connection_ref, kind, source_type, (amount_minor < 0)',
            $params,
        ));
    }

    public function cheapSales(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, int $historyDays, int $belowPercent, int $minSales): array
    {
        return array_map(static fn (array $row): CheapSale => new CheapSale((string) $row['listing_id'], (string) $row['day'], (int) $row['price'], (int) $row['usual'], (int) $row['qty']), $this->connection->fetchAllAssociative(
            'WITH sales AS (
                 SELECT listing_id, operation_date, abs(quantity) AS qty, round(amount_minor::numeric / abs(quantity)) AS price
                 FROM mo_operation
                 WHERE company_id = :company AND operation_date BETWEEN :history AND :to AND kind = :sale
                   AND listing_id IS NOT NULL AND quantity <> 0 AND amount_minor > 0
             ), usual AS (
                 SELECT listing_id, percentile_cont(0.5) WITHIN GROUP (ORDER BY price) AS price
                 FROM sales GROUP BY listing_id HAVING count(*) >= :minSales
             )
             SELECT s.listing_id::text AS listing_id, s.operation_date::text AS day, s.price::bigint AS price, round(u.price)::bigint AS usual, SUM(s.qty) AS qty
             FROM sales s JOIN usual u ON u.listing_id = s.listing_id
             WHERE s.operation_date >= :from AND s.price > 0 AND s.price * 100 < u.price * :percent
             GROUP BY s.listing_id, s.operation_date, s.price, u.price
             ORDER BY s.operation_date DESC, s.listing_id, s.price',
            ['company' => $companyId, 'history' => $from->modify("-$historyDays days")->format('Y-m-d'), 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'),
                'sale' => OperationKind::SALE->value, 'minSales' => $minSales, 'percent' => $belowPercent],
        ));
    }

    public function saleOperations(string $companyId, array $datesByListing): array
    {
        $listings = $days = [];
        foreach ($datesByListing as $listingId => $dates) {
            foreach (array_unique($dates) as $date) {
                $listings[] = (string) $listingId;
                $days[] = $date;
            }
        }
        if ([] === $listings) {
            return [];
        }
        $result = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT operation_date::text AS operation_date, '.self::RECORD_COLUMNS.' FROM mo_operation
             WHERE company_id = :company AND operation_date IN (:dates) AND kind IN (:kinds)
               AND (listing_id, operation_date) IN (SELECT * FROM unnest(CAST(:listings AS uuid[]), CAST(:days AS date[])))
             ORDER BY id',
            ['company' => $companyId, 'dates' => array_values(array_unique($days)), 'listings' => '{'.implode(',', $listings).'}', 'days' => '{'.implode(',', $days).'}',
                'kinds' => [OperationKind::SALE->value, OperationKind::RETURN->value, OperationKind::SPP->value, OperationKind::COINVESTMENT->value]],
            ['dates' => ArrayParameterType::STRING, 'kinds' => ArrayParameterType::STRING],
        ) as $row) {
            $result[(string) $row['listing_id']][(string) $row['operation_date']][] = self::operation($row);
        }

        return $result;
    }

    public function companyIds(): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn('SELECT DISTINCT company_id FROM mo_operation ORDER BY company_id');

        return $ids;
    }

    public function takeDay(DayWindow $day): array
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('MarketplaceOperations: takeDay вызывается внутри транзакции вызывающего');
        }

        $window = ['company' => $day->companyId, 'channel' => $day->channel, 'connection' => $day->connectionRef, 'date' => $day->date];
        $this->lockDay('mo:'.implode(':', $window));
        $rows = $this->connection->fetchAllAssociative(
            'SELECT '.self::RECORD_COLUMNS.' FROM mo_operation
             WHERE company_id = :company AND channel = :channel AND connection_ref = :connection AND operation_date = :date
             ORDER BY id',
            $window,
        );
        $this->connection->executeStatement(
            'DELETE FROM mo_dirty_window WHERE company_id = :company AND channel = :channel AND connection_ref = :connection AND operation_date = :date',
            $window,
        );

        return array_map(self::operation(...), $rows);
    }

    /** @param array<string, mixed> $r строка `RECORD_COLUMNS` */
    private static function operation(array $r): OperationRecord
    {
        $refs = json_decode((string) $r['source_refs'], true, 8, \JSON_THROW_ON_ERROR);

        return new OperationRecord(
            null === $r['listing_id'] ? null : (string) $r['listing_id'],
            OperationKind::from((string) $r['kind']),
            (string) $r['source_type'],
            (int) $r['amount_minor'],
            (string) $r['currency'],
            null === $r['quantity'] ? null : (int) $r['quantity'],
            \is_array($refs) ? array_values(array_map('strval', $refs)) : [],
        );
    }

    private function lockDay(string $key): void
    {
        $this->connection->executeStatement('SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))', ['key' => $key]);
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<DayWindow>
     */
    private function windows(array $rows): array
    {
        return array_map(static fn (array $r): DayWindow => new DayWindow(
            (string) $r['company_id'],
            (string) $r['channel'],
            (string) $r['connection_ref'],
            (string) $r['operation_date'],
        ), $rows);
    }
}

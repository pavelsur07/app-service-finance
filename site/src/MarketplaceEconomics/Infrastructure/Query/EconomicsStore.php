<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Infrastructure\Query;

use App\MarketplaceEconomics\Domain\DayEconomics;
use App\MarketplaceEconomics\Domain\DayEconomicsCalculator;
use App\MarketplaceEconomics\Domain\EconomicsLevel;
use App\MarketplaceOperations\Application\DTO\DayWindow;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Clock\ClockInterface;

/**
 * Таблицы `me_*` через DBAL. Замена дня целиком; транзакцией владеет вызывающий (команда).
 */
final readonly class EconomicsStore
{
    private const CHUNK = 500;
    /** Версия правил «день требует пересчёта» (изменилась отметка самовыкупа): `staleDays` её подберёт. */
    public const STALE = 'stale';
    private const COLUMNS = ['id', 'company_id', 'channel', 'connection_ref', 'operation_date', 'listing_id', 'measure', 'level', 'amount_minor', 'quantity', 'allocation_key'];

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    public function replaceDay(DayWindow $day, DayEconomics $economics, string $rulesVersion): void
    {
        $window = ['company' => $day->companyId, 'channel' => $day->channel, 'connection' => $day->connectionRef, 'date' => $day->date];
        // порядок блокировок: день канона (takeDay) раньше дня витрины
        $this->lockDay($day);
        $this->connection->executeStatement(
            'DELETE FROM me_day_line WHERE company_id = :company AND channel = :channel AND connection_ref = :connection AND operation_date = :date',
            $window,
        );

        foreach (array_chunk($economics->lines, self::CHUNK) as $chunk) {
            $rows = $params = [];
            foreach ($chunk as $line) {
                $rows[] = '('.implode(', ', array_fill(0, \count(self::COLUMNS), '?')).')';
                array_push($params, Uuid::uuid7()->toString(), $day->companyId, $day->channel, $day->connectionRef, $day->date,
                    $line->listingId, $line->measure, $line->level->value, $line->amountMinor, $line->quantity, $line->allocationKey);
            }
            $this->connection->executeStatement('INSERT INTO me_day_line ('.implode(', ', self::COLUMNS).') VALUES '.implode(', ', $rows), $params);
        }

        $this->connection->executeStatement(
            'INSERT INTO me_day (company_id, channel, connection_ref, operation_date, rules_version, canon_minor, unallocated_minor, cost_price_minor, without_cost_price, line_count, currency, refreshed_at)
             VALUES (:company, :channel, :connection, :date, :rules, :canon, :unallocated, :cost, :without, :lines, :currency, :now)
             ON CONFLICT (company_id, channel, connection_ref, operation_date) DO UPDATE SET
                rules_version = EXCLUDED.rules_version, canon_minor = EXCLUDED.canon_minor, unallocated_minor = EXCLUDED.unallocated_minor,
                cost_price_minor = EXCLUDED.cost_price_minor, without_cost_price = EXCLUDED.without_cost_price, line_count = EXCLUDED.line_count,
                currency = EXCLUDED.currency, refreshed_at = EXCLUDED.refreshed_at',
            $window + [
                'rules' => $rulesVersion,
                'canon' => $economics->canonMinor,
                'unallocated' => $economics->unallocatedMinor,
                'cost' => $economics->costPriceMinor,
                'without' => $economics->withoutCostPrice,
                'lines' => \count($economics->lines),
                'currency' => $economics->currency,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ],
        );
    }

    /**
     * Блокировка дня витрины до конца транзакции (пересчёт, пометка дня к пересчёту).
     */
    public function lockDay(DayWindow $day): void
    {
        $this->connection->executeStatement('SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))', ['key' => 'me:'.$day->key()]);
    }

    /**
     * Блокировка отметок самовыкупа компании за даты до конца транзакции — по дате, а не по дню витрины: день,
     * которого в витрине ещё нет, тоже закрыт. Пересчёт берёт её до блокировки дня витрины и до чтения отметок,
     * правка отметок — до пометки дней (`invalidateDays`): правка, закоммиченная во время первого пересчёта
     * дня, не теряется. Порядок: дата отметок → день витрины; несколько дат — по возрастанию.
     *
     * @param list<string> $dates Y-m-d
     */
    public function lockSelfBuyoutDates(string $companyId, array $dates): void
    {
        $dates = array_values(array_unique($dates));
        sort($dates);
        foreach ($dates as $date) {
            $this->connection->executeStatement('SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))', ['key' => 'me-sb:'.$companyId.':'.$date]);
        }
    }

    /**
     * Пометить посчитанные дни компании к пересчёту (cron подберёт через `staleDays`). Внутри транзакции
     * вызывающего: сначала даты отметок (`lockSelfBuyoutDates`), затем дни витрины по возрастанию ключа.
     *
     * @param list<string> $dates Y-m-d
     */
    public function invalidateDays(string $companyId, array $dates): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('EconomicsStore::invalidateDays — только внутри транзакции вызывающего.');
        }
        if ([] === $dates) {
            return;
        }
        $this->lockSelfBuyoutDates($companyId, $dates);
        $params = ['company' => $companyId, 'dates' => array_values(array_unique($dates))];
        $types = ['dates' => ArrayParameterType::STRING];
        $days = array_map(static fn (array $r): DayWindow => new DayWindow($companyId, (string) $r['channel'], (string) $r['connection_ref'], (string) $r['operation_date']), $this->connection->fetchAllAssociative(
            'SELECT channel, connection_ref, operation_date::text AS operation_date FROM me_day WHERE company_id = :company AND operation_date IN (:dates)',
            $params,
            $types,
        ));
        usort($days, static fn (DayWindow $a, DayWindow $b): int => strcmp($a->key(), $b->key()));
        foreach ($days as $day) {
            $this->lockDay($day);
        }
        $this->connection->executeStatement(
            'UPDATE me_day SET rules_version = :stale WHERE company_id = :company AND operation_date IN (:dates)',
            $params + ['stale' => self::STALE],
            $types,
        );
    }

    /**
     * Дни, посчитанные по другой версии правил витрины, — пересчитать после смены правил.
     *
     * @companyScopeExempt пересчёт обходит все компании (cron)
     *
     * @return list<DayWindow>
     */
    public function staleDays(string $rulesVersion, int $limit): array
    {
        return array_map(static fn (array $r): DayWindow => new DayWindow((string) $r['company_id'], (string) $r['channel'], (string) $r['connection_ref'], (string) $r['operation_date']), $this->connection->fetchAllAssociative(
            // дни с изменёнными отметками самовыкупа — первыми: после смены правил очередь — вся история
            'SELECT company_id, channel, connection_ref, operation_date FROM me_day WHERE rules_version <> :rules ORDER BY (rules_version = :stale) DESC, operation_date LIMIT :limit',
            ['rules' => $rulesVersion, 'stale' => self::STALE, 'limit' => max(1, $limit)],
        ));
    }

    /**
     * Для гейта: дни, где Σ строк витрины (без себестоимости и справочных) ≠ Σ канона дня.
     *
     * @companyScopeExempt системный гейт по всем компаниям
     *
     * @return list<array{company_id: string, operation_date: string, diff_minor: int}>
     */
    public function unbalancedDays(): array
    {
        $outOfCanon = EconomicsLevel::OUT_OF_CANON_SQL;
        /** @var list<array{company_id: string, operation_date: string, diff_minor: int}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            "SELECT d.company_id::text AS company_id, d.operation_date::text AS operation_date,
                    (COALESCE(SUM(l.amount_minor) FILTER (WHERE l.level NOT IN $outOfCanon), 0) - d.canon_minor)::bigint AS diff_minor
             FROM me_day d
             LEFT JOIN me_day_line l ON l.company_id = d.company_id AND l.channel = d.channel AND l.connection_ref = d.connection_ref AND l.operation_date = d.operation_date
             GROUP BY d.company_id, d.channel, d.connection_ref, d.operation_date, d.canon_minor
             HAVING COALESCE(SUM(l.amount_minor) FILTER (WHERE l.level NOT IN $outOfCanon), 0) <> d.canon_minor
             ORDER BY d.operation_date LIMIT 100",
        );

        return $rows;
    }

    /**
     * По компаниям за окно: Σ |нераспределённого дня| и Σ затрат витрины (без себестоимости, справочных,
     * внешних и переноса самовыкупов — он не меняет затраты кабинета).
     *
     * @companyScopeExempt без `$companyId` — системный гейт по всем компаниям
     *
     * @return list<array{company_id: string, unallocated_minor: int, costs_minor: int}>
     */
    public function unallocatedTotals(\DateTimeImmutable $from, \DateTimeImmutable $to, ?string $companyId = null): array
    {
        $params = ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')];
        $outOfCanon = EconomicsLevel::OUT_OF_CANON_SQL;
        $selfBuyout = DayEconomicsCalculator::SELF_BUYOUT_KEYS_SQL;
        $company = '';
        if (null !== $companyId) {
            $company = ' AND d.company_id = :company';
            $params['company'] = $companyId;
        }

        return array_map(static fn (array $r): array => ['company_id' => (string) $r['company_id'], 'unallocated_minor' => (int) $r['unallocated_minor'], 'costs_minor' => (int) $r['costs_minor']], $this->connection->fetchAllAssociative(
            "SELECT d.company_id::text AS company_id, SUM(ABS(d.unallocated_minor))::bigint AS unallocated_minor,
                    COALESCE((SELECT SUM(-l.amount_minor) FROM me_day_line l WHERE l.company_id = d.company_id AND l.operation_date BETWEEN :from AND :to
                              AND l.amount_minor < 0 AND l.level NOT IN $outOfCanon
                              AND (l.allocation_key IS NULL OR l.allocation_key NOT IN $selfBuyout)), 0)::bigint AS costs_minor
             FROM me_day d WHERE d.operation_date BETWEEN :from AND :to".$company.'
             GROUP BY d.company_id ORDER BY d.company_id',
            $params,
        ));
    }

    /**
     * Компании с витриной за период — кандидаты на недельный отчёт.
     *
     * @companyScopeExempt рассылка обходит все компании (cron)
     *
     * @return list<string>
     */
    public function companiesWithDays(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT DISTINCT company_id::text FROM me_day WHERE operation_date BETWEEN :from AND :to ORDER BY 1',
            ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')],
        ));
    }

    /**
     * Застолбить отправку недельного отчёта: true — отметки не было и она записана (отправлять),
     * false — уже отправлен. Один INSERT … ON CONFLICT DO NOTHING вне транзакции.
     */
    public function claimWeeklyReport(string $companyId, \DateTimeImmutable $weekStart, string $delivery): bool
    {
        return 1 === $this->connection->executeStatement(
            'INSERT INTO me_weekly_report (company_id, week_start, delivery, sent_at) VALUES (:company, :week, :delivery, :now)
             ON CONFLICT (company_id, week_start, delivery) DO NOTHING',
            ['company' => $companyId, 'week' => $weekStart->format('Y-m-d'), 'delivery' => $delivery, 'now' => $this->clock->now()->format('Y-m-d H:i:s')],
        );
    }

    /** Снять отметку, если отчёт не ушёл: следующий прогон отправит его. */
    public function releaseWeeklyReport(string $companyId, \DateTimeImmutable $weekStart, string $delivery): void
    {
        $this->connection->executeStatement(
            'DELETE FROM me_weekly_report WHERE company_id = :company AND week_start = :week AND delivery = :delivery',
            ['company' => $companyId, 'week' => $weekStart->format('Y-m-d'), 'delivery' => $delivery],
        );
    }
}

<?php

declare(strict_types=1);

namespace App\MarketplaceOrders\Infrastructure\Query;

use App\MarketplaceOrders\Domain\OrderLine;
use App\MarketplaceOrders\Domain\OzonOrderTranslator;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;

/**
 * Таблицы `mord_*` через DBAL. Транзакцией владеет вызывающий (команда перевода).
 */
final readonly class OrdersStore
{
    private const int CHUNK = 500;

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @companyScopeExempt без компании — для переводчика и гейта (cron), обходят все компании
     *
     * @return array<string, array{revision: int, rules: string}> dayKey → состояние
     */
    public function dayStates(?string $companyId = null): array
    {
        $states = [];
        $sql = 'SELECT company_id, channel, connection_ref, source, period_date, facts_revision, rules_version FROM mord_day';
        $rows = null === $companyId
            ? $this->connection->fetchAllAssociative($sql)
            : $this->connection->fetchAllAssociative($sql.' WHERE company_id = ?', [$companyId]);
        foreach ($rows as $row) {
            $states[self::dayKey((string) $row['company_id'], (string) $row['channel'], (string) $row['connection_ref'], (string) $row['source'], (string) $row['period_date'])] = [
                'revision' => (int) $row['facts_revision'],
                'rules' => (string) $row['rules_version'],
            ];
        }

        return $states;
    }

    /**
     * Замена дня источника кабинета целиком под блокировкой дня. Вызывается внутри транзакции —
     * блокировка живёт до её конца. День, уже переведённый с более новой ревизии (параллельный прогон),
     * не перезаписывается — `false`.
     *
     * @param list<OrderLine> $lines
     */
    public function replaceDay(string $companyId, string $channel, string $connectionRef, string $source, string $date, int $revision, array $lines): bool
    {
        $key = ['company' => $companyId, 'channel' => $channel, 'connection' => $connectionRef, 'source' => $source, 'date' => $date];
        $this->connection->executeStatement('SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))', ['key' => 'mord:'.self::dayKey($companyId, $channel, $connectionRef, $source, $date)]);
        $stored = $this->connection->fetchOne('SELECT facts_revision FROM mord_day WHERE company_id = :company AND channel = :channel AND connection_ref = :connection AND source = :source AND period_date = :date', $key);
        if (false !== $stored && (int) $stored > $revision) {
            return false;
        }
        $this->connection->executeStatement('DELETE FROM mord_line WHERE company_id = :company AND channel = :channel AND connection_ref = :connection AND source = :source AND period_date = :date', $key);

        $qty = $amount = 0;
        foreach (array_chunk($lines, self::CHUNK) as $chunk) {
            $params = [];
            foreach ($chunk as $line) {
                $qty += $line->quantity;
                $amount += $line->amountMinor;
                array_push($params, $companyId, $channel, $line->orderRef, $line->lineKey, $connectionRef, $source, $date, $line->orderDate,
                    $line->marketplaceSku, $line->size, $line->quantity, $line->amountMinor, $line->status->value, mb_substr($line->rawStatus, 0, 64));
            }
            $this->connection->executeStatement(
                'INSERT INTO mord_line (company_id, channel, order_ref, line_key, connection_ref, source, period_date, order_date, marketplace_sku, size, quantity, amount_minor, status, raw_status) VALUES '
                .implode(', ', array_fill(0, \count($chunk), '('.implode(', ', array_fill(0, 14, '?')).')')),
                $params,
            );
        }

        $this->connection->executeStatement(
            'INSERT INTO mord_day (company_id, channel, connection_ref, source, period_date, facts_revision, rules_version, row_count, control_qty, control_amount_minor, translated_at)
             VALUES (:company, :channel, :connection, :source, :date, :revision, :rules, :rows, :qty, :amount, :now)
             ON CONFLICT (company_id, channel, connection_ref, source, period_date) DO UPDATE SET
                facts_revision = EXCLUDED.facts_revision, rules_version = EXCLUDED.rules_version, row_count = EXCLUDED.row_count,
                control_qty = EXCLUDED.control_qty, control_amount_minor = EXCLUDED.control_amount_minor, translated_at = EXCLUDED.translated_at',
            $key + [
                'revision' => $revision,
                'rules' => OrderLine::RULES_VERSION,
                'rows' => \count($lines),
                'qty' => $qty,
                'amount' => $amount,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ],
        );

        return true;
    }

    /**
     * Дни, у которых строки расходятся с переведённым (число, Σ штук, Σ копеек): потерянные или чужие строки.
     *
     * @companyScopeExempt системный гейт по всем компаниям
     *
     * @return list<string> dayKey
     */
    public function mismatchedDays(): array
    {
        return array_map(
            static fn (array $row): string => self::dayKey((string) $row['company_id'], (string) $row['channel'], (string) $row['connection_ref'], (string) $row['source'], (string) $row['period_date']),
            $this->connection->fetchAllAssociative(
                'SELECT d.company_id, d.channel, d.connection_ref, d.source, d.period_date
                 FROM mord_day d
                 LEFT JOIN mord_line l ON l.company_id = d.company_id AND l.channel = d.channel AND l.connection_ref = d.connection_ref AND l.source = d.source AND l.period_date = d.period_date
                 GROUP BY d.company_id, d.channel, d.connection_ref, d.source, d.period_date, d.row_count, d.control_qty, d.control_amount_minor
                 HAVING COUNT(l.order_ref) <> d.row_count OR COALESCE(SUM(l.quantity), 0) <> d.control_qty OR COALESCE(SUM(l.amount_minor), 0) <> d.control_amount_minor
                 ORDER BY d.period_date',
            ),
        );
    }

    /**
     * Строки без переведённого дня: их не заменит ни один перевод.
     *
     * @companyScopeExempt системный гейт по всем компаниям
     */
    public function orphanLines(): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM mord_line l WHERE NOT EXISTS (SELECT 1 FROM mord_day d WHERE d.company_id = l.company_id AND d.channel = l.channel AND d.connection_ref = l.connection_ref AND d.source = l.source AND d.period_date = l.period_date)',
        );
    }

    /**
     * Статусы Ozon вне словаря переводчика → число строк.
     *
     * @companyScopeExempt системный гейт по всем компаниям
     *
     * @return array<string, int>
     */
    public function unknownStatuses(): array
    {
        $rows = $this->connection->fetchAllKeyValue(
            'SELECT raw_status, COUNT(*) FROM mord_line WHERE channel = :channel AND raw_status NOT IN (:known) GROUP BY raw_status ORDER BY raw_status',
            ['channel' => OzonOrderTranslator::CHANNEL, 'known' => array_keys(OzonOrderTranslator::STATUSES)],
            ['known' => ArrayParameterType::STRING],
        );

        return array_map(intval(...), $rows);
    }

    public static function dayKey(string $companyId, string $channel, string $connectionRef, string $source, string $date): string
    {
        return $companyId.'|'.$channel.'|'.$connectionRef.'|'.$source.'|'.$date;
    }
}

<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Infrastructure\Query;

use App\MarketplaceEconomics\Application\DTO\SelfBuyoutInput;
use App\MarketplaceEconomics\Application\DTO\SelfBuyoutRow;
use App\MarketplaceEconomics\Application\DTO\SelfBuyoutState;
use App\MarketplaceEconomics\Domain\DayEconomicsCalculator;
use App\MarketplaceEconomics\Domain\EconomicsLevel;
use App\MarketplaceEconomics\Domain\SelfBuyoutMark;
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
    private const STATE_COLUMNS = 'id::text AS id, listing_id::text AS listing_id, buyout_date::text AS buyout_date, quantity, agent_fee_minor, goods_returned';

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
     * @return array<string, SelfBuyoutMark> listingId => отметка
     */
    public function forDay(string $companyId, string $date, array $listingIds): array
    {
        if ([] === $listingIds) {
            return [];
        }
        $marks = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT listing_id::text AS listing_id, quantity, agent_fee_minor, goods_returned FROM me_self_buyout
             WHERE company_id = :company AND buyout_date = :date AND listing_id IN (:listings)',
            ['company' => $companyId, 'date' => $date, 'listings' => $listingIds],
            ['listings' => ArrayParameterType::STRING],
        ) as $row) {
            $marks[(string) $row['listing_id']] = new SelfBuyoutMark((string) $row['listing_id'], (int) $row['quantity'], (int) $row['agent_fee_minor'], (bool) $row['goods_returned']);
        }

        return $marks;
    }

    /**
     * Прежние значения отметок пакета под блокировкой строк (`FOR UPDATE` по ключу) — для журнала изменений.
     *
     * @param list<SelfBuyoutInput> $inputs
     *
     * @return array<string, SelfBuyoutState> `SelfBuyoutInput::key()` => прежнее значение
     */
    public function lockExisting(string $companyId, array $inputs): array
    {
        $found = [];
        foreach (array_chunk($inputs, self::CHUNK) as $chunk) {
            $pairs = $params = [];
            foreach ($chunk as $input) {
                $pairs[] = '(CAST(? AS uuid), CAST(? AS date))';
                array_push($params, $input->listingId, $input->date->format('Y-m-d'));
            }
            foreach ($this->connection->fetchAllAssociative(
                'SELECT '.self::STATE_COLUMNS.' FROM me_self_buyout WHERE company_id = ? AND (listing_id, buyout_date) IN ('.implode(', ', $pairs).')
                 ORDER BY listing_id, buyout_date FOR UPDATE',
                [$companyId, ...$params],
            ) as $row) {
                $state = self::state($row);
                $found[$state->listingId.'|'.$state->date] = $state;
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

    /**
     * Записать отметки: значение заменяет прежнее для листинга и дня, поэтому повтор пакета ничего не меняет.
     *
     * @param list<SelfBuyoutInput> $inputs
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
                $rows[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?)';
                array_push($params, Uuid::uuid7()->toString(), $companyId, $input->listingId, $input->date->format('Y-m-d'),
                    $input->quantity, $input->agentFeeMinor, $input->goodsReturned ? 'true' : 'false', $now, $userId);
            }
            foreach ($this->connection->fetchAllAssociative(
                'INSERT INTO me_self_buyout (id, company_id, listing_id, buyout_date, quantity, agent_fee_minor, goods_returned, updated_at, updated_by)
                 VALUES '.implode(', ', $rows).'
                 ON CONFLICT (company_id, listing_id, buyout_date) DO UPDATE SET quantity = EXCLUDED.quantity,
                    agent_fee_minor = EXCLUDED.agent_fee_minor, goods_returned = EXCLUDED.goods_returned,
                    updated_at = EXCLUDED.updated_at, updated_by = EXCLUDED.updated_by
                 RETURNING id::text AS id, listing_id::text AS listing_id, buyout_date::text AS buyout_date',
                $params,
            ) as $row) {
                $ids[$row['listing_id'].'|'.$row['buyout_date']] = (string) $row['id'];
            }
        }

        return $ids;
    }

    /**
     * Отметки компании за период для списка под Pagerfanta, новые даты сверху: учтённые витриной штуки
     * «день ждёт пересчёта» (версия правил дня витрины не текущая) и «день посчитан» (есть в витрине). Строку собирает {@see self::row()}.
     */
    public function listQuery(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, string $rulesVersion): QueryBuilder
    {
        return $this->connection->createQueryBuilder()
            ->select('s.id::text AS id', 's.listing_id::text AS listing_id', 's.buyout_date::text AS buyout_date', 's.quantity', 's.agent_fee_minor', 's.goods_returned',
                'COALESCE((SELECT SUM(l.quantity) FROM me_day_line l WHERE l.company_id = s.company_id AND l.operation_date = s.buyout_date
                    AND l.listing_id = s.listing_id AND l.measure = :measure AND l.level = :level), 0) AS matched',
                'EXISTS (SELECT 1 FROM me_day d WHERE d.company_id = s.company_id AND d.operation_date = s.buyout_date AND d.rules_version <> :rules) AS pending',
                'EXISTS (SELECT 1 FROM me_day d WHERE d.company_id = s.company_id AND d.operation_date = s.buyout_date) AS counted')
            ->from('me_self_buyout', 's')
            ->where('s.company_id = :company')
            ->andWhere('s.buyout_date BETWEEN :from AND :to')
            ->orderBy('s.buyout_date', 'DESC')
            ->addOrderBy('s.id')
            ->setParameters(['company' => $companyId, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'rules' => $rulesVersion,
                'measure' => DayEconomicsCalculator::SELF_BUYOUT, 'level' => EconomicsLevel::EXTERNAL->value]);
    }

    /** @param array<string, mixed> $row строка {@see self::listQuery()} */
    public static function row(array $row): SelfBuyoutRow
    {
        return new SelfBuyoutRow((string) $row['id'], (string) $row['listing_id'], (string) $row['buyout_date'], (int) $row['quantity'], (int) $row['matched'],
            (int) $row['agent_fee_minor'], (bool) $row['goods_returned'], (bool) $row['pending'], (bool) $row['counted']);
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

    /** @param array<string, mixed> $row */
    private static function state(array $row): SelfBuyoutState
    {
        return new SelfBuyoutState((string) $row['id'], (string) $row['listing_id'], (string) $row['buyout_date'], (int) $row['quantity'], (int) $row['agent_fee_minor'], (bool) $row['goods_returned']);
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

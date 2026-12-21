<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Infrastructure\Query;

use App\MarketplaceEconomics\Application\DTO\SelfBuyoutInput;
use App\MarketplaceEconomics\Domain\SelfBuyoutMark;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Clock\ClockInterface;

/**
 * Отметки самовыкупа `me_self_buyout` через DBAL. Транзакцией владеет вызывающий Action.
 */
final readonly class SelfBuyoutStore
{
    private const CHUNK = 500;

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
     * Записать отметки: значение заменяет прежнее для листинга и дня, поэтому повтор пакета ничего не меняет.
     *
     * @param list<SelfBuyoutInput> $inputs
     */
    public function upsert(string $companyId, array $inputs, ?string $userId): void
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        foreach (array_chunk($inputs, self::CHUNK) as $chunk) {
            $rows = $params = [];
            foreach ($chunk as $input) {
                $rows[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?)';
                array_push($params, Uuid::uuid7()->toString(), $companyId, $input->listingId, $input->date->format('Y-m-d'),
                    $input->quantity, $input->agentFeeMinor, $input->goodsReturned ? 'true' : 'false', $now, $userId);
            }
            $this->connection->executeStatement(
                'INSERT INTO me_self_buyout (id, company_id, listing_id, buyout_date, quantity, agent_fee_minor, goods_returned, updated_at, updated_by)
                 VALUES '.implode(', ', $rows).'
                 ON CONFLICT (company_id, listing_id, buyout_date) DO UPDATE SET quantity = EXCLUDED.quantity,
                    agent_fee_minor = EXCLUDED.agent_fee_minor, goods_returned = EXCLUDED.goods_returned,
                    updated_at = EXCLUDED.updated_at, updated_by = EXCLUDED.updated_by',
                $params,
            );
        }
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

    /** Удалить отметку компании; false — её уже нет. */
    public function delete(string $companyId, string $id): bool
    {
        return 1 === $this->connection->executeStatement(
            'DELETE FROM me_self_buyout WHERE company_id = :company AND id = :id',
            ['company' => $companyId, 'id' => $id],
        );
    }
}

<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Application\Service;

use App\Marketplace\Facade\MarketplaceFacade;
use App\MarketplaceSalesPlan\Domain\SalesPlanCell;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Clock\ClockInterface;
use Webmozart\Assert\Assert;

/**
 * Запись ячеек плана (DBAL, без своей транзакции): upsert по «листинг × день», количество 0 удаляет
 * строку. Транзакцию и блокировку плана компании ({@see self::lock()}) держит вызывающая точка входа.
 */
final readonly class SalesPlanWriter
{
    public const array CHANNELS = ['ozon', 'wildberries'];
    private const int CHUNK = 500;

    public function __construct(
        private Connection $connection,
        private MarketplaceFacade $marketplace,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Записи плана одной компании идут по очереди до конца транзакции. Вне транзакции снимается сразу.
     */
    public function lock(string $companyId): void
    {
        $this->connection->executeStatement(
            'SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))',
            ['key' => 'msp_plan:'.strtolower($companyId)],
        );
    }

    /**
     * Листинги компании на Ozon и WB из переданных; остальных в ответе нет.
     *
     * @param list<string> $listingIds
     *
     * @return array<string, array{channel: string, name: string}> listingId (нижний регистр) → маркетплейс и подпись
     */
    public function listings(string $companyId, array $listingIds): array
    {
        $result = [];
        foreach (array_chunk(array_values(array_unique(array_map(strtolower(...), $listingIds))), 1000) as $chunk) {
            foreach ($this->marketplace->getListingsMetaByIds($companyId, $chunk) as $meta) {
                if (\in_array($meta->marketplace, self::CHANNELS, true)) {
                    $result[strtolower($meta->id)] = [
                        'channel' => $meta->marketplace,
                        'name' => trim(($meta->supplierSku ?? $meta->sku).' '.($meta->title ?? '')),
                    ];
                }
            }
        }

        return $result;
    }

    /**
     * @param list<SalesPlanCell> $cells
     * @param array<string, string> $channels listingId → маркетплейс; у каждой ячейки должен быть
     *
     * @return int число записанных и удалённых ячеек
     */
    public function write(string $companyId, array $cells, array $channels): int
    {
        Assert::uuid($companyId);
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Запись плана требует транзакции вызывающего.');
        }

        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $deleted = array_values(array_filter($cells, static fn (SalesPlanCell $cell): bool => $cell->isDeletion()));
        $upserted = array_values(array_filter($cells, static fn (SalesPlanCell $cell): bool => !$cell->isDeletion()));

        foreach (array_chunk($deleted, self::CHUNK) as $chunk) {
            $params = [$companyId];
            foreach ($chunk as $cell) {
                array_push($params, $cell->listingId, $cell->date);
            }
            $this->connection->executeStatement(
                'DELETE FROM msp_plan_day WHERE company_id = ? AND (listing_id, plan_date) IN ('
                .implode(', ', array_fill(0, \count($chunk), '(?::uuid, ?::date)')).')',
                $params,
            );
        }

        foreach (array_chunk($upserted, self::CHUNK) as $chunk) {
            $params = [];
            foreach ($chunk as $cell) {
                $channel = $channels[$cell->listingId] ?? throw new \LogicException(sprintf('Нет маркетплейса листинга %s.', $cell->listingId));
                array_push(
                    $params,
                    Uuid::uuid7()->toString(),
                    $companyId,
                    $cell->listingId,
                    $channel,
                    $cell->date,
                    $cell->salesQty,
                    $cell->salesAmountMinor,
                    $cell->costAmountMinor,
                    $now,
                );
            }
            $this->connection->executeStatement(
                'INSERT INTO msp_plan_day (id, company_id, listing_id, channel, plan_date, sales_qty, sales_amount_minor, cost_amount_minor, updated_at)
                 VALUES '.implode(', ', array_fill(0, \count($chunk), '(?, ?, ?, ?, ?, ?, ?, ?, ?)')).'
                 ON CONFLICT (company_id, listing_id, plan_date) DO UPDATE SET
                     channel = EXCLUDED.channel,
                     sales_qty = EXCLUDED.sales_qty,
                     sales_amount_minor = EXCLUDED.sales_amount_minor,
                     cost_amount_minor = EXCLUDED.cost_amount_minor,
                     updated_at = EXCLUDED.updated_at',
                $params,
            );
        }

        return \count($cells);
    }
}

<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Application\Action;

use App\MarketplaceEconomics\Exception\SelfBuyoutNotFoundException;
use App\MarketplaceEconomics\Infrastructure\Query\EconomicsStore;
use App\MarketplaceEconomics\Infrastructure\Query\SelfBuyoutStore;
use Doctrine\DBAL\Connection;
use Webmozart\Assert\Assert;

/**
 * Удалить отметку самовыкупа компании и пометить её день витрины к пересчёту — одной транзакцией. Порядок блокировок
 * как у сохранения: день витрины, затем строка отметки.
 */
final readonly class DeleteSelfBuyoutAction
{
    public function __construct(
        private SelfBuyoutStore $selfBuyouts,
        private EconomicsStore $economics,
        private Connection $connection,
    ) {
    }

    public function __invoke(string $companyId, string $id): void
    {
        Assert::uuid($companyId);
        Assert::uuid($id);
        $this->connection->transactional(function () use ($companyId, $id): void {
            $date = $this->selfBuyouts->dateOf($companyId, $id) ?? throw new SelfBuyoutNotFoundException();
            $this->economics->invalidateDays($companyId, [$date]);
            if (!$this->selfBuyouts->delete($companyId, $id)) {
                throw new SelfBuyoutNotFoundException();
            }
        });
    }
}

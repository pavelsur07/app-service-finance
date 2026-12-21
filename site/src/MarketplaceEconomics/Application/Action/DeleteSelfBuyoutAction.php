<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Application\Action;

use App\MarketplaceEconomics\Exception\SelfBuyoutNotFoundException;
use App\MarketplaceEconomics\Infrastructure\Query\EconomicsStore;
use App\MarketplaceEconomics\Infrastructure\Query\SelfBuyoutAudit;
use App\MarketplaceEconomics\Infrastructure\Query\SelfBuyoutStore;
use App\Shared\Enum\AuditLogAction;
use Doctrine\DBAL\Connection;
use Webmozart\Assert\Assert;

/**
 * Удалить отметку самовыкупа компании, пометить её день витрины к пересчёту и записать удалённое значение в журнал —
 * одной транзакцией. Порядок блокировок как у сохранения: день витрины, затем строка отметки.
 */
final readonly class DeleteSelfBuyoutAction
{
    public function __construct(
        private SelfBuyoutStore $selfBuyouts,
        private EconomicsStore $economics,
        private SelfBuyoutAudit $audit,
        private Connection $connection,
    ) {
    }

    public function __invoke(string $companyId, string $id, ?string $userId = null): void
    {
        Assert::uuid($companyId);
        Assert::uuid($id);
        $this->connection->transactional(function () use ($companyId, $id, $userId): void {
            $date = $this->selfBuyouts->dateOf($companyId, $id) ?? throw new SelfBuyoutNotFoundException();
            $this->economics->invalidateDays($companyId, [$date]);
            $old = $this->selfBuyouts->lockOne($companyId, $id) ?? throw new SelfBuyoutNotFoundException();
            if (!$this->selfBuyouts->delete($companyId, $id)) {
                throw new SelfBuyoutNotFoundException();
            }
            $this->audit->record($companyId, [['id' => $id, 'action' => AuditLogAction::DELETE, 'diff' => SelfBuyoutAudit::deleted($old)]], $userId);
        });
    }
}

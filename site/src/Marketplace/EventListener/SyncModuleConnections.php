<?php

declare(strict_types=1);

namespace App\Marketplace\EventListener;

use App\Company\Enum\CompanyModule;
use App\Company\Event\CompanyDeletionRequestedEvent;
use App\Company\Event\CompanyModuleChanged;
use Doctrine\DBAL\Connection;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final readonly class SyncModuleConnections
{
    public function __construct(private Connection $db)
    {
    }

    #[AsEventListener]
    public function changed(CompanyModuleChanged $event): void
    {
        if (CompanyModule::MARKETPLACE !== $event->module) {
            return;
        }
        $this->db->executeStatement($event->enabled
            ? 'UPDATE marketplace_connections SET is_active = TRUE, paused_by_module = FALSE WHERE company_id = ? AND paused_by_module'
            : 'UPDATE marketplace_connections SET is_active = FALSE, paused_by_module = TRUE WHERE company_id = ? AND is_active',
            [$event->companyId]);
    }

    #[AsEventListener]
    public function deleting(CompanyDeletionRequestedEvent $event): void
    {
        // После восстановления удалённой компании подключения включает сам пользователь.
        $this->db->executeStatement('UPDATE marketplace_connections SET paused_by_module = FALSE WHERE company_id = ? AND paused_by_module', [$event->companyId]);
    }
}

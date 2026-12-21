<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221081000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'OneC: остатки выписки, постановка полного пакета в очередь и результат импорта';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE onec_package ADD balances JSONB DEFAULT NULL, ADD queued_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, ADD import_result JSONB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE onec_package DROP balances, DROP queued_at, DROP import_result');
    }
}

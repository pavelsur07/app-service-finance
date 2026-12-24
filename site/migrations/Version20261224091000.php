<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224091000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Запоминать только те подключения, которые остановлены модулем';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE marketplace_connections ADD paused_by_module BOOLEAN NOT NULL DEFAULT FALSE');
        $this->addSql('ALTER TABLE moysklad_connections ADD paused_by_module BOOLEAN NOT NULL DEFAULT FALSE');
    }

    public function down(Schema $schema): void
    {
        foreach (['marketplace_connections', 'moysklad_connections'] as $table) {
            $this->addSql("UPDATE $table SET is_active = TRUE WHERE paused_by_module");
            $this->addSql("ALTER TABLE $table DROP paused_by_module");
        }
    }
}

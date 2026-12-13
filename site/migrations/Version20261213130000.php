<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213130000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE owner_account ADD display_name VARCHAR(120), ADD version INT DEFAULT 1 NOT NULL');
        $this->addSql('ALTER TABLE partner_history ADD reason VARCHAR(500)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Сохраняем названия и историю администрирования.');
    }
}

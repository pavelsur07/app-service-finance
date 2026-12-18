<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Marketplace: optional shop name for marketplace connections';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE marketplace_connections ADD name VARCHAR(100) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->connection->executeStatement('LOCK TABLE marketplace_connections IN ACCESS EXCLUSIVE MODE');
        $this->abortIf(false !== $this->connection->fetchOne('SELECT 1 FROM marketplace_connections WHERE name IS NOT NULL LIMIT 1'), 'Marketplace connections with shop names exist.');
        $this->addSql('ALTER TABLE marketplace_connections DROP name');
    }
}

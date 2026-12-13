<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213140000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE partner_contract ADD version INT DEFAULT 1 NOT NULL');
        $this->addSql('ALTER TABLE partner_invite ADD suggestion VARCHAR(500)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Сохраняем версии согласий и предложения.');
    }
}

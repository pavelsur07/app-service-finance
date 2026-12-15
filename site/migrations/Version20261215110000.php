<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cash: bind phrase exclusions to the rule revision that was corrected';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE cash_rule_phrase_search ADD rule_id UUID DEFAULT NULL, ADD rule_revision INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->connection->executeStatement('LOCK TABLE cash_rule_phrase_search IN ACCESS EXCLUSIVE MODE');
        $this->abortIf(false !== $this->connection->fetchOne('SELECT 1 FROM cash_rule_phrase_search WHERE rule_id IS NOT NULL LIMIT 1'), 'Cash phrase exclusions linked to rule revisions exist.');
        $this->addSql('ALTER TABLE cash_rule_phrase_search DROP rule_id, DROP rule_revision');
    }
}

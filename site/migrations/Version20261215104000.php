<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215104000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cash: persist independent verification windows for phrase searches';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE cash_rule_phrase_search ADD training_from DATE DEFAULT NULL, ADD checking_from DATE DEFAULT NULL, ADD checking_to DATE DEFAULT NULL, ADD is_exclusion BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->connection->executeStatement('LOCK TABLE cash_rule_phrase_search IN ACCESS EXCLUSIVE MODE');
        $this->abortIf(false !== $this->connection->fetchOne('SELECT 1 FROM cash_rule_phrase_search WHERE training_from IS NOT NULL LIMIT 1'), 'Cash phrase searches with independent verification exist.');
        $this->addSql('ALTER TABLE cash_rule_phrase_search DROP training_from, DROP checking_from, DROP checking_to, DROP is_exclusion');
    }
}

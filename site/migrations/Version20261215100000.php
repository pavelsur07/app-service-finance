<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cash: opt-in suggestion mode, excluded from legacy automatic selection';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE cash_transaction_auto_rule ADD suggestion_only BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE cash_transaction_auto_rule ADD CONSTRAINT chk_ctar_suggestion_mode CHECK (NOT (is_active AND suggestion_only))');
    }

    public function down(Schema $schema): void
    {
        $this->connection->executeStatement('LOCK TABLE cash_transaction_auto_rule IN ACCESS EXCLUSIVE MODE');
        $this->abortIf(
            false !== $this->connection->fetchOne('SELECT 1 FROM cash_transaction_auto_rule WHERE suggestion_only LIMIT 1'),
            'Cash suggestion rules exist. Downgrading would discard their mode.',
        );
        $this->addSql('ALTER TABLE cash_transaction_auto_rule DROP suggestion_only');
    }
}

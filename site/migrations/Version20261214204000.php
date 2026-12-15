<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214204000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persist Cash auto-rule condition groups and comparison version';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE cash_transaction_auto_rule_condition ADD condition_group VARCHAR(16) DEFAULT 'REQUIRED' NOT NULL");
        $this->addSql('ALTER TABLE cash_transaction_auto_rule ADD comparison_version SMALLINT DEFAULT 1 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->connection->executeStatement('LOCK TABLE cash_transaction_auto_rule, cash_transaction_auto_rule_condition IN ACCESS EXCLUSIVE MODE');
        $this->abortIf(
            false !== $this->connection->fetchOne(
                "SELECT 1 FROM cash_transaction_auto_rule WHERE comparison_version <> 1
                 UNION ALL SELECT 1 FROM cash_transaction_auto_rule_condition WHERE condition_group <> 'REQUIRED'
                 LIMIT 1",
            ),
            'Cash auto-rules already use comparison versions or groups that the previous schema cannot represent.',
        );
        $this->addSql('ALTER TABLE cash_transaction_auto_rule_condition DROP condition_group');
        $this->addSql('ALTER TABLE cash_transaction_auto_rule DROP comparison_version');
    }
}

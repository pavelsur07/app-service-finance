<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215101000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cash: record decisions on a rule proposal per company, transaction and rule version';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE cash_auto_rule_suggestion_decision (
                company_id UUID NOT NULL REFERENCES companies (id) ON DELETE CASCADE,
                transaction_id UUID NOT NULL REFERENCES cash_transaction (id) ON DELETE CASCADE,
                rule_id UUID NOT NULL,
                revision INT NOT NULL,
                category_id UUID NOT NULL,
                actor_user_id UUID NOT NULL,
                outcome VARCHAR(9) NOT NULL CHECK (outcome IN ('accepted', 'dismissed')),
                decided_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                PRIMARY KEY (company_id, transaction_id, rule_id, revision)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_cash_rule_suggestion_transaction ON cash_auto_rule_suggestion_decision (transaction_id)');
    }

    public function down(Schema $schema): void
    {
        $this->connection->executeStatement('LOCK TABLE cash_auto_rule_suggestion_decision IN ACCESS EXCLUSIVE MODE');
        $this->abortIf(
            false !== $this->connection->fetchOne('SELECT 1 FROM cash_auto_rule_suggestion_decision LIMIT 1'),
            'Cash suggestion decisions exist. Downgrading would discard their history.',
        );
        $this->addSql('DROP TABLE cash_auto_rule_suggestion_decision');
    }
}

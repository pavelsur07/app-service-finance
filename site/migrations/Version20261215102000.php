<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215102000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cash: observe rule matches and category outcomes from actual evaluations';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE cash_auto_rule_evaluation (
                company_id UUID NOT NULL REFERENCES companies (id) ON DELETE CASCADE,
                transaction_id UUID NOT NULL REFERENCES cash_transaction (id) ON DELETE CASCADE,
                observed_on DATE NOT NULL,
                matched_rules JSONB NOT NULL,
                no_category_match BOOLEAN NOT NULL,
                category_conflict BOOLEAN NOT NULL,
                PRIMARY KEY (company_id, transaction_id, observed_on),
                CHECK (NOT (no_category_match AND category_conflict))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_cash_rule_evaluation_period ON cash_auto_rule_evaluation (company_id, observed_on, transaction_id)');
        $this->addSql('CREATE INDEX idx_cash_rule_evaluation_transaction ON cash_auto_rule_evaluation (transaction_id)');
    }

    public function down(Schema $schema): void
    {
        $this->connection->executeStatement('LOCK TABLE cash_auto_rule_evaluation IN ACCESS EXCLUSIVE MODE');
        $this->abortIf(
            false !== $this->connection->fetchOne('SELECT 1 FROM cash_auto_rule_evaluation LIMIT 1'),
            'Cash rule observations exist. Downgrading would discard their history.',
        );
        $this->addSql('DROP TABLE cash_auto_rule_evaluation');
    }
}

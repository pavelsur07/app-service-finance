<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214194000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Снимки предпросмотра и итоги подтверждённых запусков автоправил Cash';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE cash_auto_rule_run (
                company_id UUID NOT NULL REFERENCES companies(id) ON DELETE CASCADE,
                id UUID NOT NULL,
                actor_id UUID NOT NULL,
                filters JSON NOT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                confirmed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                dispatch_failed BOOLEAN NOT NULL DEFAULT FALSE,
                PRIMARY KEY (company_id, id)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE cash_auto_rule_run_item (
                company_id UUID NOT NULL,
                run_id UUID NOT NULL,
                transaction_id UUID NOT NULL,
                occurred_at DATE NOT NULL,
                currency VARCHAR(3) NOT NULL,
                direction VARCHAR(7) NOT NULL,
                amount NUMERIC(18, 2) NOT NULL,
                fingerprint VARCHAR(64) DEFAULT NULL,
                details JSON NOT NULL,
                status VARCHAR(16) NOT NULL,
                PRIMARY KEY (company_id, run_id, transaction_id),
                CONSTRAINT fk_cash_auto_rule_run_item FOREIGN KEY (company_id, run_id) REFERENCES cash_auto_rule_run(company_id, id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE INDEX idx_cash_auto_rule_run_pending ON cash_auto_rule_run_item (company_id, run_id, status, transaction_id)');
        $this->addSql('CREATE INDEX idx_cash_auto_rule_run_page ON cash_auto_rule_run_item (company_id, run_id, occurred_at, transaction_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE cash_auto_rule_run_item');
        $this->addSql('DROP TABLE cash_auto_rule_run');
    }
}

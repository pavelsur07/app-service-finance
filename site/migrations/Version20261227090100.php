<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227090100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Операции ДДС: планы и результаты пакетного назначения статьи';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE cash_assignment_batch (company_id UUID NOT NULL, id UUID NOT NULL, actor_id UUID NOT NULL, category_id UUID NOT NULL, category_name VARCHAR(255) NOT NULL, category_flow VARCHAR(4) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, confirm_key UUID DEFAULT NULL, confirmed_no INT DEFAULT NULL, confirmed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, undone_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (company_id, id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_cash_assignment_batch_key ON cash_assignment_batch (company_id, confirm_key)');
        $this->addSql('CREATE UNIQUE INDEX uniq_cash_assignment_batch_no ON cash_assignment_batch (company_id, confirmed_no)');
        $this->addSql('ALTER TABLE cash_assignment_batch ADD CONSTRAINT fk_cash_assignment_batch_company FOREIGN KEY (company_id) REFERENCES companies (id) ON DELETE CASCADE');
        $this->addSql('CREATE TABLE cash_assignment_batch_item (company_id UUID NOT NULL, batch_id UUID NOT NULL, transaction_id UUID NOT NULL, currency VARCHAR(3) NOT NULL, direction VARCHAR(7) NOT NULL, amount NUMERIC(18, 2) NOT NULL, fingerprint VARCHAR(64) NOT NULL, previous JSON DEFAULT NULL, after_fingerprint VARCHAR(64) DEFAULT NULL, PRIMARY KEY (company_id, batch_id, transaction_id))');
        $this->addSql('CREATE INDEX idx_cash_assignment_batch_item_transaction ON cash_assignment_batch_item (company_id, transaction_id)');
        $this->addSql('ALTER TABLE cash_assignment_batch_item ADD CONSTRAINT fk_cash_assignment_batch_item FOREIGN KEY (company_id, batch_id) REFERENCES cash_assignment_batch (company_id, id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE cash_assignment_batch_item');
        $this->addSql('DROP TABLE cash_assignment_batch');
    }
}

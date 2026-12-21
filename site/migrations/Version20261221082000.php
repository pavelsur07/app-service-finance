<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221082000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Finance: реестр счетов покупателям с позициями и периоды полных снимков';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE customer_invoice (
                company_id UUID NOT NULL REFERENCES companies(id) ON DELETE CASCADE,
                source VARCHAR(32) NOT NULL, connection_id UUID NOT NULL, organization_id UUID NOT NULL,
                external_id UUID NOT NULL, invoice_date DATE NOT NULL, snapshot_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                cancelled BOOLEAN NOT NULL, payload JSONB NOT NULL,
                PRIMARY KEY (company_id, source, connection_id, organization_id, external_id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_customer_invoice_period ON customer_invoice (company_id, source, connection_id, invoice_date)');
        $this->addSql(<<<'SQL'
            CREATE TABLE customer_invoice_snapshot (
                company_id UUID NOT NULL REFERENCES companies(id) ON DELETE CASCADE,
                source VARCHAR(32) NOT NULL, connection_id UUID NOT NULL, organization_id UUID NOT NULL,
                period_from DATE NOT NULL, period_to DATE NOT NULL, snapshot_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                PRIMARY KEY (company_id, source, connection_id, organization_id, period_from, period_to)
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE customer_invoice_snapshot');
        $this->addSql('DROP TABLE customer_invoice');
    }
}

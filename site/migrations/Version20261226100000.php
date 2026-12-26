<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Deals: подписанные реализации и связи с ОПиУ и взаиморасчётами';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE deal_sales (
                id UUID PRIMARY KEY, company_id UUID NOT NULL, deal_id UUID NOT NULL REFERENCES deals(id),
                counterparty_id UUID NOT NULL, actor_id UUID NOT NULL, created_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
                kind VARCHAR(16) NOT NULL, number VARCHAR(64) NOT NULL, signed_at DATE NOT NULL,
                recognized_at DATE NOT NULL, tax_date DATE NOT NULL, due_date DATE NOT NULL,
                gross NUMERIC(15,2) NOT NULL CHECK (gross > 0), vat NUMERIC(15,2) NOT NULL CHECK (vat >= 0 AND vat < gross),
                finance_id UUID NOT NULL UNIQUE, settlement_id UUID UNIQUE, item_id UUID UNIQUE,
                request JSONB NOT NULL, cancelled_at TIMESTAMPTZ, cancelled_by UUID, cancellation_reason TEXT
            )
            SQL);
        $this->addSql('CREATE INDEX deal_sale_deal ON deal_sales(deal_id)');
        $this->addSql('CREATE UNIQUE INDEX deal_active_sale ON deal_sales(company_id, deal_id) WHERE cancelled_at IS NULL');
        $this->addSql('CREATE UNIQUE INDEX deal_sale_primary_document ON deal_sales(company_id, counterparty_id, kind, number, signed_at) WHERE cancelled_at IS NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(false !== $this->connection->fetchOne('SELECT 1 FROM deal_sales LIMIT 1'), 'Есть документы реализации.');
        $this->addSql('DROP TABLE deal_sales');
    }
}

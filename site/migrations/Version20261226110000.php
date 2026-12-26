<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Deals: платежи, авансы и зачёты по документам реализации';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE deal_payments (
                id UUID PRIMARY KEY, company_id UUID NOT NULL, deal_id UUID NOT NULL REFERENCES deals(id),
                cash_id UUID NOT NULL, actor_id UUID NOT NULL, created_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
                paid_at DATE NOT NULL, gross NUMERIC(18,2) NOT NULL CHECK (gross > 0),
                vat_rate SMALLINT, advance_vat NUMERIC(18,2) NOT NULL,
                settlement_id UUID NOT NULL, item_id UUID NOT NULL,
                detached_at TIMESTAMPTZ, detached_by UUID, detach_reason TEXT
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX deal_payment_source ON deal_payments(company_id, cash_id) WHERE detached_at IS NULL');
        $this->addSql('CREATE INDEX deal_payment_parent ON deal_payments(deal_id)');
        $this->addSql('CREATE INDEX deal_payment_deal ON deal_payments(company_id, deal_id, paid_at)');
        $this->addSql('CREATE UNIQUE INDEX deal_payment_item ON deal_payments(company_id, item_id) WHERE detached_at IS NULL');
        $this->addSql(<<<'SQL'
            CREATE TABLE deal_offsets (
                id UUID PRIMARY KEY, company_id UUID NOT NULL, sale_id UUID NOT NULL REFERENCES deal_sales(id),
                payment_id UUID NOT NULL REFERENCES deal_payments(id), effective_at DATE NOT NULL,
                gross NUMERIC(18,2) NOT NULL CHECK (gross > 0), vat NUMERIC(18,2) NOT NULL, reversed_at TIMESTAMPTZ,
                UNIQUE (company_id, sale_id, payment_id)
            )
            SQL);
        $this->addSql('CREATE INDEX deal_offset_payment ON deal_offsets(payment_id)');
        $this->addSql('CREATE INDEX deal_offset_sale ON deal_offsets(sale_id)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(false !== $this->connection->fetchOne('SELECT 1 FROM deal_payments LIMIT 1'), 'Есть платежи по сделкам.');
        $this->addSql('DROP TABLE deal_offsets, deal_payments');
    }
}

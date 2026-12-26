<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Deals: распределение строки ОПиУ по сделкам';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE deal_cost_allocations (
                id UUID PRIMARY KEY, company_id UUID NOT NULL, deal_id UUID NOT NULL REFERENCES deals(id),
                document_id UUID NOT NULL, operation_id UUID NOT NULL, actor_id UUID NOT NULL,
                amount NUMERIC(15,2) NOT NULL CHECK (amount>0), incurred_on DATE NOT NULL,
                category VARCHAR(255) NOT NULL, supplier TEXT, number VARCHAR(255),
                created_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(), detached_at TIMESTAMPTZ,
                detached_by UUID, reason VARCHAR(255)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX deal_cost_active ON deal_cost_allocations(company_id,operation_id,deal_id) WHERE detached_at IS NULL');
        $this->addSql('CREATE INDEX deal_cost_by_document ON deal_cost_allocations(company_id,document_id)');
        $this->addSql('CREATE INDEX deal_cost_by_deal ON deal_cost_allocations(deal_id,company_id,incurred_on)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(false !== $this->connection->fetchOne('SELECT 1 FROM deal_cost_allocations LIMIT 1'), 'Существуют распределения ОПиУ.');
        $this->addSql('DROP TABLE deal_cost_allocations');
    }
}

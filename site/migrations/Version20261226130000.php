<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Deals: реквизиты договора и связи с календарём';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE deal_terms (deal_id UUID PRIMARY KEY REFERENCES deals(id), company_id UUID NOT NULL, contract_number VARCHAR(64), contract_date DATE, planned_date DATE, manager_id UUID, project_id UUID, center_id UUID, payment_terms TEXT, comment TEXT, version INTEGER NOT NULL)');
        $this->addSql('CREATE INDEX deal_terms_company ON deal_terms(company_id, manager_id, project_id)');
        $this->addSql('CREATE TABLE deal_schedule (id UUID PRIMARY KEY, company_id UUID NOT NULL, deal_id UUID NOT NULL REFERENCES deals(id), plan_id UUID NOT NULL UNIQUE, planned_at DATE NOT NULL, gross NUMERIC(14,2) NOT NULL CHECK (gross > 0), category_id UUID NOT NULL, actor_id UUID NOT NULL)');
        $this->addSql('CREATE INDEX deal_schedule_deal ON deal_schedule(deal_id, company_id)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(false !== $this->connection->fetchOne('SELECT 1 FROM deal_terms UNION ALL SELECT 1 FROM deal_schedule LIMIT 1'), 'Есть условия договора или строки графика.');
        $this->addSql('DROP TABLE deal_schedule, deal_terms');
    }
}

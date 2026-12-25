<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Сотрудники и версии ежемесячных ведомостей зарплаты';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE payroll_employee (
            company_id UUID NOT NULL REFERENCES companies(id) ON DELETE CASCADE,
            employee_id UUID NOT NULL, version INT NOT NULL, profile JSON NOT NULL,
            PRIMARY KEY(company_id, employee_id))');
        $this->addSql('CREATE TABLE payroll_revision (
            company_id UUID NOT NULL REFERENCES companies(id) ON DELETE CASCADE,
            period VARCHAR(7) NOT NULL, version INT NOT NULL, snapshot JSON NOT NULL,
            actor_id UUID NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
            document_id UUID REFERENCES documents(id) ON DELETE RESTRICT,
            PRIMARY KEY(company_id, period, version))');
        $this->addSql('CREATE UNIQUE INDEX uniq_payroll_document ON payroll_revision(document_id)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Ведомости хранят историю начислений.');
    }
}

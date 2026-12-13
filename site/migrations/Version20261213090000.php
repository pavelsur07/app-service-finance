<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213090000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE partner_invite (digest VARCHAR(255) NOT NULL, partner_id UUID NOT NULL, email VARCHAR(255) NOT NULL, kind VARCHAR(255) NOT NULL, expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (digest), FOREIGN KEY (partner_id) REFERENCES "owner_account" (owner_id) ON DELETE CASCADE)');
        $this->addSql('CREATE INDEX idx_partner_invite_partner_id ON partner_invite (partner_id)');
        $this->addSql('CREATE TABLE partner_contract (consent_id UUID NOT NULL, client_id UUID NOT NULL, partner_id UUID NOT NULL, suspended BOOLEAN NOT NULL, expires_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (client_id), CHECK (client_id <> partner_id), FOREIGN KEY (client_id) REFERENCES "owner_account" (owner_id) ON DELETE CASCADE, FOREIGN KEY (partner_id) REFERENCES "owner_account" (owner_id) ON DELETE CASCADE)');
        $this->addSql('CREATE INDEX idx_partner_contract_partner_id ON partner_contract (partner_id)');
        $this->addSql('CREATE TABLE partner_scope (id UUID NOT NULL, client_id UUID NOT NULL, company_id UUID NOT NULL, permission VARCHAR(255) NOT NULL, PRIMARY KEY (id), FOREIGN KEY (client_id) REFERENCES "partner_contract" (client_id) ON DELETE CASCADE, FOREIGN KEY (company_id) REFERENCES "companies" (id) ON DELETE CASCADE)');
        $this->addSql('CREATE INDEX idx_partner_scope_client_id ON partner_scope (client_id)');
        $this->addSql('CREATE UNIQUE INDEX idx_partner_scope_company_id ON partner_scope (company_id)');
        $this->addSql('CREATE TABLE partner_assignment (scope_id UUID NOT NULL, employee_id UUID NOT NULL, permission VARCHAR(255) NOT NULL, PRIMARY KEY (scope_id, employee_id), FOREIGN KEY (scope_id) REFERENCES "partner_scope" (id) ON DELETE CASCADE, FOREIGN KEY (employee_id) REFERENCES "user" (id) ON DELETE CASCADE)');
        $this->addSql('CREATE INDEX idx_partner_assignment_employee_id ON partner_assignment (employee_id)');
        $this->addSql('CREATE TABLE partner_history (id UUID NOT NULL, actor_id UUID NOT NULL, partner_id UUID NOT NULL, client_id UUID DEFAULT NULL, company_id UUID DEFAULT NULL, employee_id UUID DEFAULT NULL, event VARCHAR(255) NOT NULL, recorded_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_partner_history_partner_id ON partner_history (partner_id)');
        $this->addSql('CREATE INDEX idx_partner_history_client_id ON partner_history (client_id)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Сохраняем согласия и журнал.');
    }
}

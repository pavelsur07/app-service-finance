<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '1С — режим выписок, границы сверки, версии движений и аудит';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE onec_connection ADD reconcile_enabled BOOLEAN DEFAULT FALSE NOT NULL, ADD last_applied_at TIMESTAMP(0)');
        $this->addSql('ALTER TABLE onec_package ADD snapshot_complete BOOLEAN, ADD reconcile BOOLEAN DEFAULT FALSE NOT NULL');
        $this->addSql(<<<'SQL'
            CREATE TABLE onec_movement (
                connection_id UUID NOT NULL,
                organization_guid UUID NOT NULL,
                guid UUID NOT NULL,
                package_id UUID NOT NULL,
                transaction_id UUID,
                snapshot_at TIMESTAMPTZ(0) NOT NULL,
                source_date DATE NOT NULL,
                received JSONB NOT NULL,
                applied JSONB,
                fingerprint TEXT NOT NULL,
                issue TEXT,
                PRIMARY KEY (connection_id, organization_guid, guid),
                CONSTRAINT fk_onec_movement_org FOREIGN KEY (connection_id, organization_guid) REFERENCES onec_organization(connection_id, guid) ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE INDEX idx_onec_movement_date ON onec_movement (connection_id, organization_guid, source_date)');
        $this->addSql('CREATE UNIQUE INDEX uniq_onec_movement_owner ON onec_movement (connection_id, guid)');
        $this->addSql(<<<'SQL'
            CREATE TABLE onec_coverage (
                connection_id UUID NOT NULL,
                organization_guid UUID NOT NULL,
                period_from DATE NOT NULL,
                period_to DATE NOT NULL,
                snapshot_at TIMESTAMPTZ(0) NOT NULL,
                PRIMARY KEY (connection_id, organization_guid, period_from, period_to),
                CONSTRAINT fk_onec_coverage_org FOREIGN KEY (connection_id, organization_guid) REFERENCES onec_organization(connection_id, guid) ON DELETE CASCADE
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE onec_decision (
                connection_id UUID NOT NULL,
                organization_guid UUID NOT NULL,
                guid UUID NOT NULL,
                package_id UUID NOT NULL,
                actor UUID,
                decided_at TIMESTAMPTZ(0) NOT NULL,
                changes JSONB NOT NULL,
                action TEXT NOT NULL,
                PRIMARY KEY (connection_id, organization_guid, guid, package_id, action),
                CONSTRAINT fk_onec_decision_org FOREIGN KEY (connection_id, organization_guid) REFERENCES onec_organization(connection_id, guid) ON DELETE CASCADE
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE onec_exchange (
                connection_id UUID NOT NULL, organization_guid UUID NOT NULL, kind TEXT NOT NULL,
                enabled_at TIMESTAMPTZ(0), success_at TIMESTAMPTZ(0), notified_at TIMESTAMPTZ(0),
                package_id UUID, result JSONB,
                PRIMARY KEY (connection_id, organization_guid, kind),
                CONSTRAINT fk_onec_exchange_org FOREIGN KEY (connection_id, organization_guid)
                    REFERENCES onec_organization(connection_id, guid) ON DELETE CASCADE
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Отключите режим, сохранив версии и аудит.');
    }
}

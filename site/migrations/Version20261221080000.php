<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221080000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'OneC: банковские счета организаций и привязка к денежным счетам';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE onec_bank_account (
                connection_id UUID NOT NULL REFERENCES onec_connection(id) ON DELETE CASCADE,
                guid UUID NOT NULL, organization_guid UUID NOT NULL,
                number VARCHAR(20) NOT NULL, bik VARCHAR(9) NOT NULL, bank_name VARCHAR(255) NOT NULL,
                currency VARCHAR(3) NOT NULL, present BOOLEAN NOT NULL,
                money_account_id UUID REFERENCES money_account(id) ON DELETE SET NULL,
                PRIMARY KEY (connection_id, guid),
                FOREIGN KEY (connection_id, organization_guid) REFERENCES onec_organization(connection_id, guid) ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE INDEX idx_onec_bank_org ON onec_bank_account (connection_id, organization_guid)');
        $this->addSql('CREATE UNIQUE INDEX uniq_onec_money_account ON onec_bank_account (money_account_id) WHERE money_account_id IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE onec_bank_account');
    }
}

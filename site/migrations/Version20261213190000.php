<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213190000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE partner_proposal (
                id UUID PRIMARY KEY,
                client_id UUID NOT NULL REFERENCES owner_account(owner_id) ON DELETE CASCADE,
                partner_id UUID NOT NULL REFERENCES owner_account(owner_id) ON DELETE CASCADE,
                client_email VARCHAR(255) NOT NULL,
                partner_email VARCHAR(255) NOT NULL,
                permissions JSON NOT NULL,
                valid_until TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                expires_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                CHECK (client_id <> partner_id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX idx_proposal_client ON partner_proposal (client_id)');
        $this->addSql('CREATE INDEX idx_proposal_partner ON partner_proposal (partner_id, expires_at)');
        $this->addSql('CREATE INDEX idx_partner_invite_email ON partner_invite (email, expires_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_partner_invite_email');
        $this->addSql('DROP TABLE partner_proposal');
    }
}

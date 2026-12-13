<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213080000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE owner_account (owner_id UUID PRIMARY KEY REFERENCES "user"(id) ON DELETE CASCADE, outsourcer BOOLEAN NOT NULL DEFAULT FALSE)');
        $this->addSql('CREATE TABLE account_member (account_id UUID NOT NULL REFERENCES owner_account(owner_id) ON DELETE CASCADE, user_id UUID NOT NULL REFERENCES "user"(id) ON DELETE CASCADE, PRIMARY KEY (account_id, user_id), CHECK (account_id <> user_id))');
        $this->addSql('CREATE INDEX idx_account_employee ON account_member (user_id)');
        $this->addSql('ALTER TABLE companies ADD account_id UUID DEFAULT NULL REFERENCES owner_account(owner_id), ADD CONSTRAINT company_account_owner CHECK (account_id = user_id) NOT VALID');
        $this->addSql('CREATE INDEX idx_company_account ON companies (account_id)');
        // Все пути записи, включая работающую во время выкладки предыдущую версию приложения.
        $this->addSql(<<<'SQL'
            CREATE FUNCTION company_link_owner_account() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                INSERT INTO owner_account(owner_id) VALUES (NEW.user_id) ON CONFLICT DO NOTHING;
                NEW.account_id := NEW.user_id;
                RETURN NEW;
            END
            $$
            SQL);
        $this->addSql('CREATE TRIGGER company_link_account BEFORE INSERT OR UPDATE OF user_id ON companies FOR EACH ROW EXECUTE FUNCTION company_link_owner_account()');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Данные аккаунтов и команды сохраняются при откате приложения.');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224151000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Связи подтверждённых возвратов ДДС с исходными операциями';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE cash_refund (
                company_id UUID NOT NULL REFERENCES companies(id) ON DELETE CASCADE,
                original_id UUID NOT NULL REFERENCES cash_transaction(id) ON DELETE CASCADE,
                refund_id UUID PRIMARY KEY REFERENCES cash_transaction(id) ON DELETE CASCADE,
                CHECK (original_id <> refund_id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_cash_refund_company ON cash_refund (company_id)');
        $this->addSql('CREATE INDEX idx_cash_refund_original ON cash_refund (original_id, company_id)');
        // Массовое редактирование и импорт могут менять реквизиты в обход ORM.
        $this->addSql(<<<'SQL'
            CREATE FUNCTION detach_cash_refund() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                DELETE FROM cash_refund WHERE company_id = OLD.company_id AND (original_id = OLD.id OR refund_id = OLD.id);
                RETURN NEW;
            END
            $$
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER detach_cash_refund AFTER UPDATE OF
                deleted_at, company_id, amount, currency, direction, occurred_at, counterparty_id, is_transfer, money_account_id
            ON cash_transaction FOR EACH ROW WHEN (
                (OLD.deleted_at, OLD.company_id, OLD.amount, OLD.currency, OLD.direction, OLD.occurred_at, OLD.counterparty_id, OLD.is_transfer, OLD.money_account_id)
                IS DISTINCT FROM
                (NEW.deleted_at, NEW.company_id, NEW.amount, NEW.currency, NEW.direction, NEW.occurred_at, NEW.counterparty_id, NEW.is_transfer, NEW.money_account_id)
            ) EXECUTE FUNCTION detach_cash_refund()
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TRIGGER detach_cash_refund ON cash_transaction');
        $this->addSql('DROP FUNCTION detach_cash_refund()');
        $this->addSql('DROP TABLE cash_refund');
    }
}

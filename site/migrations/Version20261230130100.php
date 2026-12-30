<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230130100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Баланс — очередь и связь с источниками ДДС, без переноса истории';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE balance_cash_sources (
                company_id uuid NOT NULL, source_id uuid NOT NULL, document_id uuid,
                fingerprint varchar(64), failure text, due timestamp(0), PRIMARY KEY(company_id,source_id),
                CONSTRAINT fk_cash_balance_post FOREIGN KEY(company_id,document_id) REFERENCES balance_operations(company_id,id) ON DELETE RESTRICT
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_cash_balance_post ON balance_cash_sources(company_id,document_id)');
        $this->addSql('CREATE INDEX idx_balance_cash_due ON balance_cash_sources(due) WHERE due IS NOT NULL');
        $this->addSql(<<<'SQL'
            CREATE FUNCTION balance_cash_changed() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                tenant uuid := COALESCE(NEW.company_id, OLD.company_id);
                src uuid;
                pair_id uuid;
            BEGIN
                IF TG_TABLE_NAME = 'money_account' THEN
                    UPDATE balance_cash_sources s SET due=clock_timestamp()
                    WHERE s.company_id=tenant AND s.source_id IN (
                        SELECT COALESCE(tr.id,t.id) FROM cash_transaction t
                        LEFT JOIN cash_transfer tr ON tr.company_id=t.company_id AND tr.deleted_at IS NULL
                            AND (tr.source_transaction_id=t.id OR tr.target_transaction_id=t.id)
                        WHERE t.company_id=tenant AND t.money_account_id=NEW.id AND t.deleted_at IS NULL
                            AND t.occurred_at >= LEAST(OLD.opening_balance_date,NEW.opening_balance_date)
                            AND t.occurred_at < GREATEST(OLD.opening_balance_date,NEW.opening_balance_date)
                    );
                    RETURN NULL;
                END IF;
                IF TG_TABLE_NAME = 'cash_transaction_split' THEN
                    src := COALESCE(NEW.cash_transaction_id, OLD.cash_transaction_id);
                ELSE
                    src := COALESCE(NEW.id, OLD.id);
                END IF;
                -- Первичная загрузка старых платежей возможна только через подтверждение истории.
                IF TG_OP = 'INSERT' AND TG_TABLE_NAME <> 'cash_transaction_split' THEN
                    INSERT INTO balance_cash_sources(company_id,source_id,due)
                    SELECT tenant,src,clock_timestamp() FROM balance_books b
                    WHERE b.company_id=tenant AND b.cash_settings->>'owner' IS NOT NULL
                    ON CONFLICT(company_id,source_id) DO UPDATE SET due=clock_timestamp();
                ELSE
                    UPDATE balance_cash_sources SET due=clock_timestamp() WHERE company_id=tenant AND source_id=src;
                END IF;
                IF TG_TABLE_NAME = 'cash_transaction' AND TG_OP <> 'INSERT' THEN
                    SELECT id INTO pair_id FROM cash_transfer WHERE company_id=tenant
                        AND (source_transaction_id=src OR target_transaction_id=src) AND deleted_at IS NULL;
                    IF FOUND THEN
                        UPDATE balance_cash_sources SET due=clock_timestamp() WHERE company_id=tenant AND source_id=pair_id;
                    END IF;
                END IF;
                RETURN NULL;
            END $$;
            SQL);
        $this->addSql('CREATE TRIGGER balance_cash_changed AFTER UPDATE OF opening_balance_date ON money_account FOR EACH ROW WHEN (OLD.opening_balance_date IS DISTINCT FROM NEW.opening_balance_date) EXECUTE FUNCTION balance_cash_changed()');
        foreach (['cash_transaction' => 'occurred_at,direction,amount,currency,money_account_id,counterparty_id,cashflow_category_id,is_transfer,deleted_at', 'cash_transaction_split' => 'amount,cashflow_category_id,cash_transaction_id', 'cash_transfer' => 'source_transaction_id,target_transaction_id,deleted_at'] as $table => $columns) {
            $this->addSql("CREATE TRIGGER balance_cash_changed AFTER INSERT OR DELETE OR UPDATE OF $columns ON $table FOR EACH ROW EXECUTE FUNCTION balance_cash_changed()");
        }
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM balance_cash_sources LIMIT 1'), 'Уже есть источники ДДС.');
        foreach (['money_account', 'cash_transaction', 'cash_transaction_split', 'cash_transfer'] as $table) {
            $this->addSql("DROP TRIGGER balance_cash_changed ON $table");
        }
        $this->addSql('DROP FUNCTION balance_cash_changed()');
        $this->addSql('DROP TABLE balance_cash_sources');
    }
}

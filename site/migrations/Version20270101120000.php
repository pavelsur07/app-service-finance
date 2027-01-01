<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Баланс — очередь начислений по документам ОПиУ, без переноса истории';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE balance_accrual_sources (
                company_id uuid NOT NULL, source_id uuid NOT NULL, document_id uuid, payment_id uuid,
                fingerprint varchar(64), failure text, due timestamp(0), PRIMARY KEY(company_id,source_id),
                CONSTRAINT fk_balance_accrual_post FOREIGN KEY(company_id,document_id) REFERENCES balance_operations(company_id,id) ON DELETE RESTRICT
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_balance_accrual_post ON balance_accrual_sources(company_id,document_id)');
        $this->addSql('CREATE INDEX idx_balance_accrual_due ON balance_accrual_sources(due) WHERE due IS NOT NULL');
        $this->addSql('CREATE INDEX idx_balance_accrual_payment ON balance_accrual_sources(company_id,payment_id) WHERE payment_id IS NOT NULL');
        $this->addSql(<<<'SQL'
            CREATE FUNCTION balance_accrual_changed() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                tenant uuid;
                src uuid;
                day date;
            BEGIN
                -- Строку могли перенести в другой документ: отмечаем оба, в одном порядке у всех транзакций.
                FOR src IN
                    SELECT DISTINCT id FROM unnest(CASE WHEN TG_TABLE_NAME = 'documents'
                        THEN ARRAY[(to_jsonb(NEW)->>'id')::uuid, (to_jsonb(OLD)->>'id')::uuid]
                        ELSE ARRAY[(to_jsonb(NEW)->>'document_id')::uuid, (to_jsonb(OLD)->>'document_id')::uuid] END) AS ids(id)
                    WHERE id IS NOT NULL ORDER BY id
                LOOP
                    IF TG_TABLE_NAME = 'documents' THEN
                        tenant := COALESCE(NEW.company_id, OLD.company_id);
                        day := COALESCE(NEW.date, OLD.date)::date;
                    ELSE
                        SELECT d.company_id,d.date::date INTO tenant,day FROM documents d WHERE d.id=src;
                        CONTINUE WHEN NOT FOUND;
                    END IF;
                    -- Документ пишут построчно: одна отметка на транзакцию. Чужую отметку обновляем всегда,
                    -- даже за ту же секунду: строка очереди остаётся под блокировкой до commit этой правки.
                    UPDATE balance_accrual_sources s SET due=CURRENT_TIMESTAMP
                    WHERE s.company_id=tenant AND s.source_id=src AND (s.due IS NULL OR s.xmin <> pg_current_xact_id()::xid);
                    IF TG_OP <> 'DELETE' THEN
                        INSERT INTO balance_accrual_sources(company_id,source_id,due)
                        SELECT tenant,src,CURRENT_TIMESTAMP FROM balance_books b
                        WHERE b.company_id=tenant AND b.cash_settings->>'owner' IS NOT NULL AND (b.cash_settings->>'accrualFrom')::date <= day
                        ON CONFLICT(company_id,source_id) DO UPDATE SET due=CURRENT_TIMESTAMP
                        WHERE balance_accrual_sources.due IS NULL OR balance_accrual_sources.xmin <> pg_current_xact_id()::xid;
                    END IF;
                END LOOP;
                RETURN NULL;
            END $$;
            SQL);
        $this->addSql('CREATE TRIGGER balance_accrual_changed AFTER INSERT OR DELETE OR UPDATE OF date,status,source,type,cash_transaction_id,project_direction_id,deleted_at ON documents FOR EACH ROW EXECUTE FUNCTION balance_accrual_changed()');
        $this->addSql('CREATE TRIGGER balance_accrual_changed AFTER INSERT OR DELETE OR UPDATE OF amount,category_id,project_direction_id,document_id ON document_operations FOR EACH ROW EXECUTE FUNCTION balance_accrual_changed()');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM balance_accrual_sources LIMIT 1'), 'Уже есть источники начислений.');
        foreach (['documents', 'document_operations'] as $table) {
            $this->addSql("DROP TRIGGER balance_accrual_changed ON $table");
        }
        $this->addSql('DROP FUNCTION balance_accrual_changed()');
        $this->addSql('DROP TABLE balance_accrual_sources');
    }
}

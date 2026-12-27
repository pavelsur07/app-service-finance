<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227050000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Подписанные корректировки сделок и возвраты покупателям';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE deal_offsets DROP CONSTRAINT deal_offsets_company_id_sale_id_payment_id_key');
        $this->addSql('CREATE INDEX deal_offset_pair ON deal_offsets(company_id,sale_id,payment_id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE deal_corrections (
                id uuid PRIMARY KEY, company_id uuid NOT NULL, deal_id uuid NOT NULL REFERENCES deals(id),
                actor_id uuid NOT NULL, sale_id uuid NOT NULL REFERENCES deal_sales(id), counterparty_id uuid NOT NULL,
                number varchar(64) NOT NULL, signed_at date NOT NULL, request jsonb NOT NULL, lines jsonb NOT NULL,
                gross numeric(18,2) NOT NULL, vat numeric(18,2) NOT NULL, debt_delta numeric(18,2) NOT NULL,
                credits jsonb NOT NULL, credit_used numeric(18,2) NOT NULL,
                payable numeric(18,2) NOT NULL CHECK (payable>=0 AND credit_used>=0 AND gross=debt_delta-payable+credit_used),
                finance_id uuid, settlement_id uuid, payable_item_id uuid,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT deal_correction_number UNIQUE (company_id,counterparty_id,number,signed_at)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE deal_refunds (
                id uuid PRIMARY KEY, company_id uuid NOT NULL, deal_id uuid NOT NULL REFERENCES deals(id),
                actor_id uuid NOT NULL, payment_id uuid REFERENCES deal_payments(id), correction_id uuid REFERENCES deal_corrections(id),
                cash_id uuid NOT NULL, paid_at date NOT NULL, request jsonb NOT NULL, item_id uuid NOT NULL, allocation_id uuid NOT NULL,
                gross numeric(18,2) NOT NULL CHECK (gross>0), vat numeric(18,2) NOT NULL,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                CHECK (num_nonnulls(payment_id, correction_id)=1),
                CONSTRAINT deal_refund_cash UNIQUE (company_id,cash_id)
            )
            SQL);
        foreach (['deal_corrections' => ['sale_id', 'deal_id', 'payable_item_id'], 'deal_refunds' => ['payment_id', 'correction_id', 'deal_id', 'item_id']] as $table => $keys) {
            foreach ($keys as $key) {
                $this->addSql("CREATE INDEX {$table}_{$key} ON {$table} ({$key},company_id)");
            }
        }
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM deal_corrections UNION ALL SELECT 1 FROM deal_refunds LIMIT 1'), 'Есть история корректировок или возвратов.');
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM deal_offsets GROUP BY company_id,sale_id,payment_id HAVING count(*)>1 LIMIT 1'), 'Есть повторные зачёты.');
        $this->addSql('DROP INDEX deal_offset_pair');
        $this->addSql('ALTER TABLE deal_offsets ADD CONSTRAINT deal_offsets_company_id_sale_id_payment_id_key UNIQUE(company_id,sale_id,payment_id)');
        $this->addSql('DROP TABLE deal_refunds');
        $this->addSql('DROP TABLE deal_corrections');
    }
}

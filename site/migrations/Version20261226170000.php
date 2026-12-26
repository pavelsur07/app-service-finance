<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Распределение одного поступления по сделкам покупателя с сохранением истории переназначения.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE deal_payments ADD assigned_at DATE CHECK(assigned_at>=paid_at), ADD distribution_hash VARCHAR(64), ADD source_gross NUMERIC(18,2) CHECK(source_gross>=gross), ADD reassigned NUMERIC(18,2) DEFAULT 0 NOT NULL CHECK(reassigned>=0 AND reassigned+unallocated<=gross)');
        foreach (['source' => 'cash_id', 'item' => 'item_id'] as $name => $column) {
            $this->addSql("DROP INDEX deal_payment_$name");
            $this->addSql("CREATE INDEX deal_payment_$name ON deal_payments(company_id, $column) WHERE detached_at IS NULL");
        }
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(false !== $this->connection->fetchOne('SELECT 1 FROM deal_payments WHERE distribution_hash IS NOT NULL OR assigned_at>paid_at LIMIT 1'), 'Есть история распределений.');
        foreach (['source' => 'cash_id', 'item' => 'item_id'] as $name => $column) {
            $this->addSql("DROP INDEX deal_payment_$name");
            $this->addSql("CREATE UNIQUE INDEX deal_payment_$name ON deal_payments(company_id, $column) WHERE detached_at IS NULL");
        }
        $this->addSql('ALTER TABLE deal_payments DROP assigned_at, DROP distribution_hash, DROP source_gross, DROP reassigned');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Частичные реализации. Документ без разбивки закрывает весь договор.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE deal_sales ADD breakdown JSONB');
        $this->addSql('ALTER TABLE deal_payments ADD unallocated NUMERIC(18,2) DEFAULT 0 NOT NULL CHECK(unallocated>=0 AND unallocated<=gross)');
        $this->addSql('DROP INDEX deal_active_sale');
        $this->addSql('CREATE INDEX deal_active_sales ON deal_sales(company_id,deal_id,recognized_at) WHERE cancelled_at IS NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(false !== $this->connection->fetchOne('SELECT 1 FROM deal_sales WHERE breakdown IS NOT NULL LIMIT 1'), 'Есть история частичных реализаций.');
        $this->abortIf(false !== $this->connection->fetchOne('SELECT 1 FROM deal_payments WHERE unallocated>0 LIMIT 1'), 'Есть нераспределённые платежи.');
        $this->addSql('ALTER TABLE deal_payments DROP unallocated');
        $this->addSql('DROP INDEX deal_active_sales');
        $this->addSql('CREATE UNIQUE INDEX deal_active_sale ON deal_sales(company_id,deal_id) WHERE cancelled_at IS NULL');
        $this->addSql('ALTER TABLE deal_sales DROP breakdown');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Deals: НДС и плановые затраты по позиции без пересчёта истории';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE deal_items ADD vat_mode VARCHAR(12), ADD vat_rate SMALLINT, ADD vat_amount NUMERIC(18,2), ADD planned_cost NUMERIC(18,2)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(false !== $this->connection->fetchOne('SELECT 1 FROM deal_items WHERE vat_mode IS NOT NULL OR planned_cost IS NOT NULL LIMIT 1'), 'Есть позиции с НДС или плановыми затратами.');
        $this->addSql('ALTER TABLE deal_items DROP vat_mode, DROP vat_rate, DROP vat_amount, DROP planned_cost');
    }
}

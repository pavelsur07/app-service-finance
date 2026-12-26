<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Deals: входной НДС по расходам';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE deal_charges ADD input_vat NUMERIC(18,2), ADD deductible_vat NUMERIC(18,2)');
        $this->addSql('ALTER TABLE deal_sales ADD cost_document_id UUID UNIQUE');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(false !== $this->connection->fetchOne('SELECT 1 FROM deal_charges WHERE input_vat IS NOT NULL OR deductible_vat IS NOT NULL LIMIT 1'), 'Есть расходы с входным НДС.');
        $this->addSql('ALTER TABLE deal_charges DROP input_vat, DROP deductible_vat');
        $this->addSql('ALTER TABLE deal_sales DROP cost_document_id');
    }
}

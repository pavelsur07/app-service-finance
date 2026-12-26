<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Статья ОПиУ по умолчанию для типа расхода сделки';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE deal_charge_types ADD expense_category_id UUID DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(false !== $this->connection->fetchOne('SELECT 1 FROM deal_charge_types WHERE expense_category_id IS NOT NULL LIMIT 1'), 'Настроены статьи расходов.');
        $this->addSql('ALTER TABLE deal_charge_types DROP expense_category_id');
    }
}

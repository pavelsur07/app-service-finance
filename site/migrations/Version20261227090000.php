<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Операции ДДС: загрузка, создавшая операцию, и полные итоги строк импорта';
    }

    public function up(Schema $schema): void
    {
        // Прежним операциям загрузка не приписывается: достоверной связи у них нет.
        $this->addSql('ALTER TABLE cash_transaction ADD import_log_id UUID DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_cash_transaction_company_import_log ON cash_transaction (company_id, import_log_id)');
        $this->addSql('ALTER TABLE import_log ADD matched_count INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE import_log ADD skipped_count INT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_cash_transaction_company_import_log');
        $this->addSql('ALTER TABLE cash_transaction DROP import_log_id');
        $this->addSql('ALTER TABLE import_log DROP matched_count');
        $this->addSql('ALTER TABLE import_log DROP skipped_count');
    }
}

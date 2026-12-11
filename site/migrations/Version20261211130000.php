<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Месячная проверка статей ДДС (docs/tasks/cash-category-monthly-review): ИИ-перепроверка. Только новая таблица.
 */
final class Version20261211130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cash: cash_category_ai_check';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE cash_category_ai_check (transaction_id UUID NOT NULL, company_id UUID NOT NULL, task_id UUID NOT NULL, checked_category_id UUID NOT NULL, requested_by_user_id UUID NOT NULL, requested_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, answered_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, ai_category_id UUID DEFAULT NULL, confidence NUMERIC(5, 4) DEFAULT NULL, PRIMARY KEY (transaction_id))');
        $this->addSql('CREATE INDEX idx_cash_category_ai_check_company_task ON cash_category_ai_check (company_id, task_id)');
        $this->addSql('ALTER TABLE cash_category_ai_check ADD CONSTRAINT fk_cash_category_ai_check_company FOREIGN KEY (company_id) REFERENCES companies (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE cash_category_ai_check ADD CONSTRAINT fk_cash_category_ai_check_transaction FOREIGN KEY (transaction_id) REFERENCES cash_transaction (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE cash_category_ai_check');
    }
}

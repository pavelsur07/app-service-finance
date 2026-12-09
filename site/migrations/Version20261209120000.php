<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Проверка статей ДДС (docs/tasks/cash-category-review): закрытые проверки, вердикты, порог существенности.
 * Новые таблицы пустые, данные не переносятся; индекс по дате создания операций — для периода проверки.
 */
final class Version20261209120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cash: cash_category_review, cash_category_review_item, cash_category_review_setting';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE cash_category_review (id UUID NOT NULL, company_id UUID NOT NULL, period_from TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, period_to TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, closed_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, closed_by_user_id UUID NOT NULL, materiality_threshold NUMERIC(18, 2) DEFAULT NULL, materiality_source VARCHAR(16) NOT NULL, checked_count INT NOT NULL, corrected_count INT NOT NULL, self_checked_count INT NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_cash_category_review_period ON cash_category_review (company_id, period_from)');
        $this->addSql('CREATE INDEX idx_cash_category_review_company_closed ON cash_category_review (company_id, closed_at)');
        $this->addSql('ALTER TABLE cash_category_review ADD CONSTRAINT fk_cash_category_review_company FOREIGN KEY (company_id) REFERENCES companies (id) ON DELETE CASCADE');

        $this->addSql('CREATE TABLE cash_category_review_item (id UUID NOT NULL, company_id UUID NOT NULL, transaction_id UUID NOT NULL, review_id UUID DEFAULT NULL, kind VARCHAR(16) NOT NULL, reasons JSON NOT NULL, source VARCHAR(16) NOT NULL, verdict VARCHAR(16) NOT NULL, category_before_id UUID DEFAULT NULL, category_after_id UUID DEFAULT NULL, self_check BOOLEAN NOT NULL, decided_by_user_id UUID NOT NULL, decided_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_cash_category_review_item_open ON cash_category_review_item (transaction_id) WHERE (review_id IS NULL)');
        $this->addSql('CREATE INDEX idx_cash_category_review_item_company_review ON cash_category_review_item (company_id, review_id)');
        $this->addSql('CREATE INDEX idx_cash_category_review_item_transaction ON cash_category_review_item (transaction_id)');
        $this->addSql('CREATE INDEX idx_cash_category_review_item_review ON cash_category_review_item (review_id)');
        $this->addSql('ALTER TABLE cash_category_review_item ADD CONSTRAINT fk_cash_category_review_item_company FOREIGN KEY (company_id) REFERENCES companies (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE cash_category_review_item ADD CONSTRAINT fk_cash_category_review_item_transaction FOREIGN KEY (transaction_id) REFERENCES cash_transaction (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE cash_category_review_item ADD CONSTRAINT fk_cash_category_review_item_review FOREIGN KEY (review_id) REFERENCES cash_category_review (id) ON DELETE CASCADE');

        $this->addSql('CREATE TABLE cash_category_review_setting (company_id UUID NOT NULL, materiality_threshold NUMERIC(18, 2) DEFAULT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_by_user_id UUID DEFAULT NULL, PRIMARY KEY (company_id))');
        $this->addSql('ALTER TABLE cash_category_review_setting ADD CONSTRAINT fk_cash_category_review_setting_company FOREIGN KEY (company_id) REFERENCES companies (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE cash_category_review_item');
        $this->addSql('DROP TABLE cash_category_review');
        $this->addSql('DROP TABLE cash_category_review_setting');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * MarketplaceSalesPlan (Stage 1 marketplace-sales-plan): план продаж «листинг × день».
 * Только новая пустая таблица — откат удаляет её без потери чужих данных.
 */
final class Version20261130120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'MarketplaceSalesPlan: msp_plan_day';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE msp_plan_day (id UUID NOT NULL, company_id UUID NOT NULL, listing_id UUID NOT NULL, channel VARCHAR(16) NOT NULL, plan_date DATE NOT NULL, sales_qty INT NOT NULL, sales_amount_minor BIGINT NOT NULL, cost_amount_minor BIGINT NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (id), CONSTRAINT chk_msp_plan_day_values CHECK (sales_qty > 0 AND sales_amount_minor >= 0 AND cost_amount_minor >= 0), CONSTRAINT chk_msp_plan_day_channel CHECK (channel IN (\'ozon\', \'wildberries\')))');
        $this->addSql('CREATE UNIQUE INDEX uniq_msp_plan_day_cell ON msp_plan_day (company_id, listing_id, plan_date)');
        $this->addSql('CREATE INDEX idx_msp_plan_day_company_date ON msp_plan_day (company_id, plan_date)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE msp_plan_day');
    }
}

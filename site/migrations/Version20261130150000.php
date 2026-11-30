<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * MarketplaceOrders (Stage 4 marketplace-sales-plan): строки заказов Ozon и продаж WB с днём заказа и
 * состояние перевода дней. Новые пустые таблицы — заполняет `app:marketplace-orders:translate` из фактов;
 * откат удаляет их без потери исходных данных.
 */
final class Version20261130150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'MarketplaceOrders: mord_line, mord_day';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE mord_line (company_id UUID NOT NULL, channel VARCHAR(16) NOT NULL, order_ref VARCHAR(64) NOT NULL, line_key VARCHAR(255) NOT NULL, connection_ref VARCHAR(64) NOT NULL, source VARCHAR(16) NOT NULL, period_date DATE NOT NULL, order_date DATE NOT NULL, marketplace_sku VARCHAR(64) NOT NULL, size VARCHAR(64) NOT NULL, quantity INT NOT NULL, amount_minor BIGINT NOT NULL, status VARCHAR(16) NOT NULL, raw_status VARCHAR(64) NOT NULL, PRIMARY KEY (company_id, channel, order_ref, line_key, connection_ref, source))');
        $this->addSql('CREATE INDEX idx_mord_line_company_order_date ON mord_line (company_id, order_date)');
        $this->addSql('CREATE INDEX idx_mord_line_day ON mord_line (company_id, channel, connection_ref, source, period_date)');
        $this->addSql('CREATE TABLE mord_day (company_id UUID NOT NULL, channel VARCHAR(16) NOT NULL, connection_ref VARCHAR(64) NOT NULL, source VARCHAR(16) NOT NULL, period_date DATE NOT NULL, facts_revision INT NOT NULL, rules_version VARCHAR(32) NOT NULL, row_count INT NOT NULL, control_qty BIGINT NOT NULL, control_amount_minor BIGINT NOT NULL, translated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (company_id, channel, connection_ref, source, period_date))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE mord_line');
        $this->addSql('DROP TABLE mord_day');
    }
}

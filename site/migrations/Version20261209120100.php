<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Индекс периода проверки статей ДДС на `cash_transaction` строится КОНКУРЕНТНО: обычный
 * `CREATE INDEX` держал бы запись в таблицу (ручные операции, импорт) всё время построения.
 * `CONCURRENTLY` не работает в транзакции — миграция нетранзакционная, отдельно от таблиц проверки.
 * Неудачное построение оставляет INVALID-индекс: он снимается перед повтором.
 */
final class Version20261209120100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Builds cash_transaction (company_id, created_at) index concurrently for category review.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $invalid = $this->connection->fetchOne(
            "SELECT 1 FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid
             WHERE c.relname = 'idx_cash_transaction_company_created_at' AND NOT i.indisvalid",
        );
        if (false !== $invalid) {
            $this->addSql('DROP INDEX CONCURRENTLY idx_cash_transaction_company_created_at');
        }
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_cash_transaction_company_created_at ON cash_transaction (company_id, created_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS idx_cash_transaction_company_created_at');
    }
}

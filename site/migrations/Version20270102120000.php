<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Builds audit_log (company_id, entity_class, created_at, id, actor_user_id) index concurrently for cash history.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $invalid = $this->connection->fetchOne(
            "SELECT 1 FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid
             WHERE c.relname = 'idx_audit_company_class_date_id' AND NOT i.indisvalid",
        );
        if (false !== $invalid) {
            $this->addSql('DROP INDEX CONCURRENTLY idx_audit_company_class_date_id');
        }
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_audit_company_class_date_id ON audit_log (company_id, entity_class, created_at, id, actor_user_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS idx_audit_company_class_date_id');
    }
}

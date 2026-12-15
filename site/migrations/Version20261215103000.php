<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215103000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cash: preserve suggestion mode on legacy saves and retain every observed outcome';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE FUNCTION cash_preserve_suggestion_mode() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                NEW.is_active := false;
                RETURN NEW;
            END;
            $$
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER cash_preserve_suggestion_mode
            BEFORE UPDATE OF is_active ON cash_transaction_auto_rule
            FOR EACH ROW
            WHEN (OLD.suggestion_only AND NEW.suggestion_only AND NEW.is_active)
            EXECUTE FUNCTION cash_preserve_suggestion_mode()
            SQL);
        $this->addSql('ALTER TABLE cash_auto_rule_evaluation DROP CONSTRAINT cash_auto_rule_evaluation_check');
    }

    public function down(Schema $schema): void
    {
        $this->connection->executeStatement('LOCK TABLE cash_auto_rule_evaluation IN ACCESS EXCLUSIVE MODE');
        $this->abortIf(
            false !== $this->connection->fetchOne('SELECT 1 FROM cash_auto_rule_evaluation WHERE no_category_match AND category_conflict LIMIT 1'),
            'Cash evaluations with both outcomes exist. Downgrading would discard observations.',
        );
        $this->addSql('ALTER TABLE cash_auto_rule_evaluation ADD CONSTRAINT cash_auto_rule_evaluation_check CHECK (NOT (no_category_match AND category_conflict))');
        $this->addSql('DROP TRIGGER cash_preserve_suggestion_mode ON cash_transaction_auto_rule');
        $this->addSql('DROP FUNCTION cash_preserve_suggestion_mode()');
    }
}

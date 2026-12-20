<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220070000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cash: история действий, версия и исходная дата экземпляра серии';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE payment_plan_change (company_id UUID NOT NULL, batch_id UUID NOT NULL, plan_id UUID NOT NULL, actor_id UUID NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, old_date DATE DEFAULT NULL, new_date DATE DEFAULT NULL, previous JSON NOT NULL, version INT NOT NULL, undone BOOLEAN DEFAULT false NOT NULL, PRIMARY KEY (company_id, batch_id, plan_id))');
        $this->addSql('CREATE INDEX idx_payment_change_actor ON payment_plan_change (company_id, actor_id, batch_id)');
        $this->addSql('CREATE INDEX idx_payment_change_plan ON payment_plan_change (plan_id)');
        $this->addSql('ALTER TABLE payment_plan_change ADD CONSTRAINT FK_2833688E899029B FOREIGN KEY (plan_id) REFERENCES payment_plan (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE payment_plan ADD original_date DATE DEFAULT NULL');
        $this->addSql('ALTER TABLE payment_plan ADD version INT DEFAULT 1 NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_payment_occurrence ON payment_plan (recurrence_rule_id, original_date)');
    }

    public function down(Schema $schema): void
    {
        $this->connection->executeStatement('LOCK TABLE payment_plan, payment_plan_change IN ACCESS EXCLUSIVE MODE');
        $this->abortIf(false !== $this->connection->fetchOne('SELECT 1 FROM payment_plan_change UNION ALL SELECT 1 FROM payment_plan WHERE original_date IS NOT NULL LIMIT 1'), 'Есть история или экземпляры серии.');
        $this->addSql('DROP TABLE payment_plan_change');
        $this->addSql('DROP INDEX uniq_payment_occurrence');
        $this->addSql('ALTER TABLE payment_plan DROP original_date, DROP version');
    }
}

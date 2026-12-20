<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cash: уникальный ключ предложения автозаполнения месяца в компании';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payment_plan ADD autofill_key VARCHAR(64) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_payment_autofill ON payment_plan (company_id, autofill_key)');
    }

    public function down(Schema $schema): void
    {
        $this->connection->executeStatement('LOCK TABLE payment_plan IN ACCESS EXCLUSIVE MODE');
        $this->abortIf(false !== $this->connection->fetchOne("SELECT 1 FROM payment_plan WHERE source='AUTOFILL' OR autofill_key IS NOT NULL LIMIT 1"), 'Есть планы автозаполнения.');
        $this->addSql('DROP INDEX uniq_payment_autofill');
        $this->addSql('ALTER TABLE payment_plan DROP autofill_key');
    }
}

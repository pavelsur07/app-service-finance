<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220080000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cash: валюта плана без счёта, NULL для прежних рублёвых планов';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payment_plan ADD currency VARCHAR(3) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->connection->executeStatement('LOCK TABLE payment_plan, payment_plan_change IN ACCESS EXCLUSIVE MODE');
        $this->abortIf(false !== $this->connection->fetchOne("SELECT 1 FROM payment_plan WHERE currency IS NOT NULL UNION ALL SELECT 1 FROM payment_plan_change WHERE previous->>'currency' <> 'RUB' LIMIT 1"), 'Есть валютные планы или история.');
        $this->addSql('ALTER TABLE payment_plan DROP currency');
    }
}

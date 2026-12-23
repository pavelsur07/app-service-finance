<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remember rejected cash operations per plan and explicit confirmations';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payment_plan ADD rejected_transactions JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE payment_plan_match ADD confirmed BOOLEAN DEFAULT FALSE NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payment_plan_match DROP confirmed');
        $this->addSql('ALTER TABLE payment_plan DROP rejected_transactions');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214212000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store card payment evidence captured by Cash imports';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE cash_transaction ADD card_payment JSONB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->connection->executeStatement('LOCK TABLE cash_transaction IN ACCESS EXCLUSIVE MODE');
        $this->abortIf(
            false !== $this->connection->fetchOne('SELECT 1 FROM cash_transaction WHERE card_payment IS NOT NULL LIMIT 1'),
            'Cash card evidence has already been imported.',
        );
        $this->addSql('ALTER TABLE cash_transaction DROP card_payment');
    }
}

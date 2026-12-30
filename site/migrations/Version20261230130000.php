<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Баланс — настройки ДДС в книге компании. Автопроведение по умолчанию выключено.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE balance_books ADD cash_settings JSONB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM balance_books WHERE cash_settings IS NOT NULL LIMIT 1'), 'Настройки ДДС уже используются.');
        $this->addSql('ALTER TABLE balance_books DROP cash_settings');
    }
}

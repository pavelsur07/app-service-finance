<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Отключённые модули кабинета. Без записи все модули доступны.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE company_disabled_modules (
            id UUID PRIMARY KEY,
            company_id UUID NOT NULL REFERENCES companies(id) ON DELETE CASCADE,
            module_code VARCHAR(32) NOT NULL,
            disabled_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
            disabled_by UUID NOT NULL,
            UNIQUE (company_id, module_code)
        )');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE company_disabled_modules');
    }
}

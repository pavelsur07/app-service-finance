<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'OneC: дата начала загрузки выписки у привязки банковского счёта';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE onec_bank_account ADD import_from DATE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE onec_bank_account DROP import_from');
    }
}

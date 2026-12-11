<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Месячная проверка статей ДДС (docs/tasks/cash-category-monthly-review): функции тарифа.
 * Только добавление; функции выключены во всех тарифах — включает администратор.
 */
final class Version20261211120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Billing: billing_tariffs.features';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE billing_tariffs ADD features JSON DEFAULT '[]' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE billing_tariffs DROP features');
    }
}

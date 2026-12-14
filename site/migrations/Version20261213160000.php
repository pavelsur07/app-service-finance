<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Курсы ЦБ РФ для отчёта ДДС в рублях (docs/tasks/cashflow-report-rub, Stage 1): рублей за
 * единицу валюты на дату установления курса. Только новая пустая таблица, существующие данные
 * не трогаются. Обратимо: down() удаляет таблицу, курсы заново загружает cron
 * `app:cash:fx-rates:sync`.
 */
final class Version20261213160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cash: fx_rate — official CBR exchange rates per currency and date';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE fx_rate (currency VARCHAR(3) NOT NULL, rate_date DATE NOT NULL, rate NUMERIC(18, 8) NOT NULL, PRIMARY KEY (currency, rate_date))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE fx_rate');
    }
}

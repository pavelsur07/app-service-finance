<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'MarketplaceEconomics: цена продажи в отметке самовыкупа, несколько отметок товара за день с разными ценами';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE me_self_buyout ADD sale_price_minor BIGINT DEFAULT NULL');
        $this->addSql('ALTER TABLE me_self_buyout ADD CONSTRAINT chk_me_self_buyout_sale_price CHECK (sale_price_minor > 0)');
        $this->addSql('DROP INDEX uniq_me_self_buyout');
        $this->addSql('CREATE UNIQUE INDEX uniq_me_self_buyout ON me_self_buyout (company_id, listing_id, buyout_date, sale_price_minor) NULLS NOT DISTINCT');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(false !== $this->connection->fetchOne('SELECT 1 FROM me_self_buyout WHERE sale_price_minor IS NOT NULL LIMIT 1'), 'Есть отметки с ценой продажи: откат её удалит.');
        $this->addSql('DROP INDEX uniq_me_self_buyout');
        $this->addSql('ALTER TABLE me_self_buyout DROP COLUMN sale_price_minor');
        $this->addSql('CREATE UNIQUE INDEX uniq_me_self_buyout ON me_self_buyout (company_id, listing_id, buyout_date)');
    }
}

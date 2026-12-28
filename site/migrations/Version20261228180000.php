<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'MarketplaceEconomics: цель самовыкупа — продвижение или возврат товара; прежние отметки — продвижение';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE me_self_buyout ADD purpose VARCHAR(16) DEFAULT 'promotion' NOT NULL");
        $this->addSql("ALTER TABLE me_self_buyout ADD CONSTRAINT chk_me_self_buyout_purpose CHECK (purpose IN ('promotion', 'goods_return'))");
        $this->addSql('DROP INDEX uniq_me_self_buyout');
        $this->addSql('CREATE UNIQUE INDEX uniq_me_self_buyout ON me_self_buyout (company_id, listing_id, buyout_date, sale_price_minor, purpose) NULLS NOT DISTINCT');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(false !== $this->connection->fetchOne("SELECT 1 FROM me_self_buyout WHERE purpose <> 'promotion' LIMIT 1"), 'Есть отметки с целью «Возврат товара»: откат потеряет цель.');
        $this->addSql('DROP INDEX uniq_me_self_buyout');
        $this->addSql('ALTER TABLE me_self_buyout DROP COLUMN purpose');
        $this->addSql('CREATE UNIQUE INDEX uniq_me_self_buyout ON me_self_buyout (company_id, listing_id, buyout_date, sale_price_minor) NULLS NOT DISTINCT');
    }
}

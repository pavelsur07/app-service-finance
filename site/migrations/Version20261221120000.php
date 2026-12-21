<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'MarketplaceEconomics: me_self_buyout — отметки самовыкупов «N штук SKU в дату»';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE me_self_buyout (id UUID NOT NULL, company_id UUID NOT NULL, listing_id UUID NOT NULL, buyout_date DATE NOT NULL, quantity INT NOT NULL, agent_fee_minor BIGINT NOT NULL, goods_returned BOOLEAN NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_by UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_me_self_buyout ON me_self_buyout (company_id, listing_id, buyout_date)');
        $this->addSql('CREATE INDEX idx_me_self_buyout_company_date ON me_self_buyout (company_id, buyout_date)');
        $this->addSql('ALTER TABLE me_self_buyout ADD CONSTRAINT chk_me_self_buyout_values CHECK (quantity > 0 AND agent_fee_minor >= 0)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(false !== $this->connection->fetchOne('SELECT 1 FROM me_self_buyout LIMIT 1'), 'Есть отметки самовыкупов: откат их удалит.');
        $this->addSql('DROP TABLE me_self_buyout');
    }
}

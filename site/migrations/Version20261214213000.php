<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214213000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store company-specific links between bank merchant names and counterparties';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE cash_merchant_alias (
            company_id UUID NOT NULL,
            normalized_name VARCHAR(160) NOT NULL,
            display_name VARCHAR(160) NOT NULL,
            counterparty_id UUID NOT NULL,
            CONSTRAINT cash_merchant_alias_company_id_fkey FOREIGN KEY (company_id) REFERENCES companies (id) ON DELETE CASCADE,
            CONSTRAINT cash_merchant_alias_counterparty_id_fkey FOREIGN KEY (counterparty_id) REFERENCES counterparty (id) ON DELETE CASCADE,
            PRIMARY KEY (company_id, normalized_name, counterparty_id)
        )');
        $this->addSql('CREATE INDEX idx_cash_merchant_alias_counterparty ON cash_merchant_alias (counterparty_id)');
    }

    public function down(Schema $schema): void
    {
        $this->connection->executeStatement('LOCK TABLE cash_merchant_alias IN ACCESS EXCLUSIVE MODE');
        $this->abortIf(
            false !== $this->connection->fetchOne('SELECT 1 FROM cash_merchant_alias LIMIT 1'),
            'Cash merchant links have already been configured.',
        );
        $this->addSql('DROP TABLE cash_merchant_alias');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227070000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'История подписанных дополнительных соглашений к сделкам';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE deal_amendments (
                id uuid PRIMARY KEY, company_id uuid NOT NULL, deal_id uuid NOT NULL REFERENCES deals(id),
                actor_id uuid NOT NULL, number varchar(64) NOT NULL, signed_at date NOT NULL,
                version integer NOT NULL CHECK (version>0),
                request jsonb NOT NULL, before_state jsonb NOT NULL, after_state jsonb NOT NULL,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT deal_amendment_version UNIQUE (deal_id,company_id,version),
                CONSTRAINT deal_amendment_document UNIQUE (company_id,deal_id,number,signed_at)
            )
            SQL);
        $this->addSql('CREATE INDEX deal_amendment_date ON deal_amendments(company_id,deal_id,signed_at,version)');
    }

    public function down(Schema $schema): void
    {
        // Не допускаем первую запись между проверкой и удалением таблицы.
        $this->connection->executeStatement('LOCK TABLE deal_amendments IN ACCESS EXCLUSIVE MODE');
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM deal_amendments LIMIT 1'), 'Есть история дополнительных соглашений.');
        $this->addSql('DROP TABLE deal_amendments');
    }
}

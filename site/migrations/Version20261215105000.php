<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215105000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cash: remember rule candidate dismissals per company and definition';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE cash_rule_candidate_dismissal (
                company_id UUID NOT NULL, candidate_key VARCHAR(64) NOT NULL, actor_user_id UUID NOT NULL,
                dismissed_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                PRIMARY KEY (company_id, candidate_key),
                CONSTRAINT fk_cash_rule_candidate_dismissal_company FOREIGN KEY (company_id) REFERENCES companies (id) ON DELETE CASCADE
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->connection->executeStatement('LOCK TABLE cash_rule_candidate_dismissal IN ACCESS EXCLUSIVE MODE');
        $this->abortIf(false !== $this->connection->fetchOne('SELECT 1 FROM cash_rule_candidate_dismissal LIMIT 1'), 'Cash rule candidate dismissals exist.');
        $this->addSql('DROP TABLE cash_rule_candidate_dismissal');
    }
}

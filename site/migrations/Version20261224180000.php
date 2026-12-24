<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Решение по ОПиУ для подтверждённого возврата ДДС';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE cash_refund_pl (
                refund_id UUID PRIMARY KEY REFERENCES cash_refund(refund_id) ON DELETE RESTRICT,
                company_id UUID NOT NULL REFERENCES companies(id) ON DELETE CASCADE,
                decision VARCHAR(12) NOT NULL,
                original_document_id UUID REFERENCES documents(id) ON DELETE RESTRICT,
                refund_document_id UUID UNIQUE REFERENCES documents(id) ON DELETE RESTRICT,
                actor_id UUID NOT NULL,
                decided_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                CHECK ((decision = 'exclude' AND original_document_id IS NULL AND refund_document_id IS NULL)
                    OR (decision = 'keep' AND original_document_id IS NOT NULL AND refund_document_id IS NULL)
                    OR (decision = 'reverse' AND original_document_id IS NOT NULL AND refund_document_id IS NOT NULL
                        AND original_document_id <> refund_document_id))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_cash_refund_pl_company ON cash_refund_pl (company_id)');
        $this->addSql('CREATE INDEX idx_cash_refund_pl_original ON cash_refund_pl (original_document_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE cash_refund_pl');
    }
}

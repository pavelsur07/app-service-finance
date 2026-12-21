<?php

declare(strict_types=1);

namespace App\OneC\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\Schema\SchemaExtension;
use Doctrine\DBAL\Schema\Schema;

final readonly class OneCSchemaExtension implements SchemaExtension
{
    public function extend(Schema $schema): void
    {
        $bank = $schema->getTable('onec_bank_account');
        $bank->addIndex(['connection_id', 'organization_guid'], 'idx_onec_bank_org');
        $bank->addUniqueIndex(['money_account_id'], 'uniq_onec_money_account', ['where' => '(money_account_id IS NOT NULL)']);
        $bank->addForeignKeyConstraint('money_account', ['money_account_id'], ['id'], ['onDelete' => 'SET NULL'], 'onec_bank_account_money_account_id_fkey');
        $bank->addForeignKeyConstraint('onec_organization', ['connection_id', 'organization_guid'], ['connection_id', 'guid'], ['onDelete' => 'CASCADE'], 'onec_bank_account_connection_id_organization_guid_fkey');

        $connection = $schema->getTable('onec_connection');
        $connection->addForeignKeyConstraint('companies', ['company_id'], ['id'], ['onDelete' => 'CASCADE'], 'onec_connection_company_id_fkey');
        $connection->addForeignKeyConstraint('user', ['created_by_user_id'], ['id'], ['onDelete' => 'SET NULL'], 'onec_connection_created_by_user_id_fkey');
    }
}

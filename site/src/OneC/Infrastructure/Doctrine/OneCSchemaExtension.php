<?php

declare(strict_types=1);

namespace App\OneC\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\Schema\SchemaExtension;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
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

        $table = $schema->createTable('onec_movement');
        $table->addColumn('connection_id', 'guid');
        $table->addColumn('organization_guid', 'guid');
        $table->addColumn('guid', 'guid');
        $table->addColumn('package_id', 'guid');
        $table->addColumn('transaction_id', 'guid', ['notnull' => false]);
        $table->addColumn('snapshot_at', 'datetimetz_immutable');
        $table->addColumn('source_date', 'date_immutable');
        $table->addColumn('received', 'jsonb');
        $table->addColumn('applied', 'jsonb', ['notnull' => false]);
        $table->addColumn('fingerprint', 'text');
        $table->addColumn('issue', 'text', ['notnull' => false]);
        $table->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('connection_id', 'organization_guid', 'guid')->create());
        $table->addForeignKeyConstraint('onec_organization', ['connection_id', 'organization_guid'], ['connection_id', 'guid'], ['onDelete' => 'CASCADE'], 'fk_onec_movement_org');
        $table->addIndex(['connection_id', 'organization_guid', 'source_date'], 'idx_onec_movement_date');
        $table->addUniqueIndex(['connection_id', 'guid'], 'uniq_onec_movement_owner');

        $table = $schema->createTable('onec_coverage');
        $table->addColumn('connection_id', 'guid');
        $table->addColumn('organization_guid', 'guid');
        $table->addColumn('period_from', 'date_immutable');
        $table->addColumn('period_to', 'date_immutable');
        $table->addColumn('snapshot_at', 'datetimetz_immutable');
        $table->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('connection_id', 'organization_guid', 'period_from', 'period_to')->create());
        $table->addForeignKeyConstraint('onec_organization', ['connection_id', 'organization_guid'], ['connection_id', 'guid'], ['onDelete' => 'CASCADE'], 'fk_onec_coverage_org');

        $table = $schema->createTable('onec_decision');
        $table->addColumn('connection_id', 'guid');
        $table->addColumn('organization_guid', 'guid');
        $table->addColumn('guid', 'guid');
        $table->addColumn('package_id', 'guid');
        $table->addColumn('actor', 'guid', ['notnull' => false]);
        $table->addColumn('decided_at', 'datetimetz_immutable');
        $table->addColumn('changes', 'jsonb');
        $table->addColumn('action', 'text');
        $table->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('connection_id', 'organization_guid', 'guid', 'package_id', 'action')->create());
        $table->addForeignKeyConstraint('onec_organization', ['connection_id', 'organization_guid'], ['connection_id', 'guid'], ['onDelete' => 'CASCADE'], 'fk_onec_decision_org');

        $table = $schema->createTable('onec_exchange');
        $table->addColumn('connection_id', 'guid');
        $table->addColumn('organization_guid', 'guid');
        $table->addColumn('kind', 'text');
        foreach (['enabled_at', 'success_at', 'notified_at'] as $date) {
            $table->addColumn($date, 'datetimetz_immutable', ['notnull' => false]);
        }
        $table->addColumn('package_id', 'guid', ['notnull' => false]);
        $table->addColumn('result', 'jsonb', ['notnull' => false]);
        $table->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('connection_id', 'organization_guid', 'kind')->create());
        $table->addForeignKeyConstraint('onec_organization', ['connection_id', 'organization_guid'], ['connection_id', 'guid'], ['onDelete' => 'CASCADE'], 'fk_onec_exchange_org');
    }
}

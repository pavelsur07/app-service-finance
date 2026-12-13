<?php

declare(strict_types=1);

namespace App\Company\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\Schema\SchemaExtension;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;

final readonly class PartnerSchemaExtension implements SchemaExtension
{
    public function extend(Schema $schema): void
    {
        $table = $schema->createTable('partner_challenge');
        $table->addColumn('user_id', Types::GUID);
        $table->addColumn('binding', Types::STRING, ['length' => 64]);
        $table->addColumn('digest', Types::STRING, ['length' => 255]);
        $table->addColumn('expires_at', Types::DATETIME_MUTABLE);
        $table->addColumn('attempts', Types::INTEGER);
        $table->addColumn('failures', Types::INTEGER);
        $table->addColumn('window_start', Types::DATETIME_MUTABLE);
        $table->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('user_id')->create());
        $table->addForeignKeyConstraint('user', ['user_id'], ['id'], ['onDelete' => 'CASCADE']);

        $table = $schema->createTable('partner_invite');
        $table->addColumn('digest', Types::STRING, ['length' => 255]);
        $table->addColumn('partner_id', Types::GUID);
        $table->addColumn('email', Types::STRING, ['length' => 255]);
        $table->addColumn('kind', Types::STRING, ['length' => 255]);
        $table->addColumn('expires_at', Types::DATETIME_MUTABLE);
        $table->addColumn('suggestion', Types::STRING, ['length' => 500, 'notnull' => false]);
        $table->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('digest')->create());
        $table->addIndex(['partner_id'], 'idx_partner_invite_partner_id');
        $table->addForeignKeyConstraint('owner_account', ['partner_id'], ['owner_id'], ['onDelete' => 'CASCADE']);
        $table->addIndex(['email', 'expires_at'], 'idx_partner_invite_email');

        $table = $schema->createTable('partner_proposal');
        $table->addColumn('id', Types::GUID);
        foreach (['client', 'partner'] as $side) {
            $table->addColumn($side.'_id', Types::GUID);
            $table->addColumn($side.'_email', Types::STRING, ['length' => 255]);
            $table->addForeignKeyConstraint('owner_account', [$side.'_id'], ['owner_id'], ['onDelete' => 'CASCADE']);
        }
        $table->addColumn('permissions', Types::JSON);
        $table->addColumn('valid_until', Types::DATETIMETZ_MUTABLE, ['notnull' => false]);
        $table->addColumn('expires_at', Types::DATETIMETZ_MUTABLE);
        $table->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create());
        $table->addUniqueIndex(['client_id'], 'idx_proposal_client');
        $table->addIndex(['partner_id', 'expires_at'], 'idx_proposal_partner');

        $table = $schema->createTable('partner_contract');
        $table->addColumn('consent_id', Types::GUID);
        $table->addColumn('client_id', Types::GUID);
        $table->addColumn('partner_id', Types::GUID);
        $table->addColumn('suspended', Types::BOOLEAN);
        $table->addColumn('expires_at', Types::DATETIME_MUTABLE, ['notnull' => false]);
        $table->addColumn('version', Types::INTEGER, ['default' => 1]);
        $table->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('client_id')->create());
        $table->addIndex(['partner_id'], 'idx_partner_contract_partner_id');
        $table->addForeignKeyConstraint('owner_account', ['client_id'], ['owner_id'], ['onDelete' => 'CASCADE']);
        $table->addForeignKeyConstraint('owner_account', ['partner_id'], ['owner_id'], ['onDelete' => 'CASCADE']);

        $table = $schema->createTable('partner_scope');
        $table->addColumn('id', Types::GUID);
        $table->addColumn('client_id', Types::GUID);
        $table->addColumn('company_id', Types::GUID);
        $table->addColumn('permission', Types::STRING, ['length' => 255]);
        $table->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create());
        $table->addIndex(['client_id'], 'idx_partner_scope_client_id');
        $table->addUniqueIndex(['company_id'], 'idx_partner_scope_company_id');
        $table->addForeignKeyConstraint('partner_contract', ['client_id'], ['client_id'], ['onDelete' => 'CASCADE']);
        $table->addForeignKeyConstraint('companies', ['company_id'], ['id'], ['onDelete' => 'CASCADE']);

        $table = $schema->createTable('partner_assignment');
        $table->addColumn('scope_id', Types::GUID);
        $table->addColumn('employee_id', Types::GUID);
        $table->addColumn('permission', Types::STRING, ['length' => 255]);
        $table->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('scope_id', 'employee_id')->create());
        $table->addIndex(['employee_id'], 'idx_partner_assignment_employee_id');
        $table->addForeignKeyConstraint('partner_scope', ['scope_id'], ['id'], ['onDelete' => 'CASCADE']);
        $table->addForeignKeyConstraint('user', ['employee_id'], ['id'], ['onDelete' => 'CASCADE']);

        $table = $schema->createTable('partner_history');
        $table->addColumn('id', Types::GUID);
        $table->addColumn('actor_id', Types::GUID);
        $table->addColumn('partner_id', Types::GUID);
        $table->addColumn('client_id', Types::GUID, ['notnull' => false]);
        $table->addColumn('company_id', Types::GUID, ['notnull' => false]);
        $table->addColumn('employee_id', Types::GUID, ['notnull' => false]);
        $table->addColumn('event', Types::STRING, ['length' => 255]);
        $table->addColumn('reason', Types::STRING, ['length' => 500, 'notnull' => false]);
        $table->addColumn('recorded_at', Types::DATETIME_MUTABLE);
        $table->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create());
        $table->addIndex(['partner_id'], 'idx_partner_history_partner_id');
        $table->addIndex(['client_id'], 'idx_partner_history_client_id');
    }
}

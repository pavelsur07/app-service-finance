<?php

declare(strict_types=1);

namespace App\Company\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\Schema\SchemaExtension;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;

final readonly class AccountSchemaExtension implements SchemaExtension
{
    public function extend(Schema $schema): void
    {
        $account = $schema->createTable('owner_account');
        $account->addColumn('owner_id', Types::GUID);
        $account->addColumn('outsourcer', Types::BOOLEAN, ['default' => false]);
        $account->addColumn('display_name', Types::STRING, ['length' => 120, 'notnull' => false]);
        $account->addColumn('version', Types::INTEGER, ['default' => 1]);
        $account->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('owner_id')->create());
        $account->addForeignKeyConstraint('user', ['owner_id'], ['id'], ['onDelete' => 'CASCADE']);

        $members = $schema->createTable('account_member');
        $members->addColumn('account_id', Types::GUID);
        $members->addColumn('user_id', Types::GUID);
        $members->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('account_id', 'user_id')->create());
        $members->addIndex(['user_id'], 'idx_account_employee');
        $members->addForeignKeyConstraint('owner_account', ['account_id'], ['owner_id'], ['onDelete' => 'CASCADE']);
        $members->addForeignKeyConstraint('user', ['user_id'], ['id'], ['onDelete' => 'CASCADE']);

        $companies = $schema->getTable('companies');
        $companies->addColumn('account_id', Types::GUID, ['notnull' => false]);
        $companies->addIndex(['account_id'], 'idx_company_account');
        $companies->addForeignKeyConstraint('owner_account', ['account_id'], ['owner_id']);
    }
}

<?php

declare(strict_types=1);

namespace App\Payroll\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\Schema\SchemaExtension;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;

final readonly class PayrollSchemaExtension implements SchemaExtension
{
    public function extend(Schema $schema): void
    {
        $employee = $schema->createTable('payroll_employee');
        $revision = $schema->createTable('payroll_revision');
        foreach ([$employee, $revision] as $table) {
            $table->addColumn('company_id', Types::GUID);
            $table->addColumn('version', Types::INTEGER);
        }
        $employee->addColumn('employee_id', Types::GUID);
        $employee->addColumn('profile', Types::JSON);
        $employee->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('company_id', 'employee_id')->create());
        $revision->addColumn('period', Types::STRING, ['length' => 7]);
        $revision->addColumn('snapshot', Types::JSON);
        $revision->addColumn('actor_id', Types::GUID);
        $revision->addColumn('created_at', Types::DATETIME_MUTABLE);
        $revision->addColumn('document_id', Types::GUID, ['notnull' => false]);
        $revision->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('company_id', 'period', 'version')->create());
        $revision->addUniqueIndex(['document_id'], 'uniq_payroll_document');
        $revision->addForeignKeyConstraint('documents', ['document_id'], ['id'], ['onDelete' => 'RESTRICT']);
        foreach ([$employee, $revision] as $table) {
            $table->addForeignKeyConstraint('companies', ['company_id'], ['id'], ['onDelete' => 'CASCADE']);
        }
    }
}

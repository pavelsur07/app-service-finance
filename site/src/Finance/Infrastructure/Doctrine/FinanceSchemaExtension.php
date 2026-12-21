<?php

declare(strict_types=1);

namespace App\Finance\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\Schema\SchemaExtension;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;

/**
 * ОПиУ: ключи на ЦФО, уникальность дневных итогов с учётом ЦФО.
 *
 * Объекты существуют в БД (миграции), но не выводятся из атрибутов сущностей; без этого описания
 * diff схемы предлагает их удалить. Устройство — {@see SchemaExtension}.
 */
final readonly class FinanceSchemaExtension implements SchemaExtension
{
    public function extend(Schema $schema): void
    {
        foreach (['customer_invoice', 'customer_invoice_snapshot'] as $name) {
            $table = $schema->createTable($name);
            $table->addColumn('company_id', Types::GUID);
            $table->addForeignKeyConstraint('companies', ['company_id'], ['id'], ['onDelete' => 'CASCADE']);
            $table->addColumn('source', Types::STRING, ['length' => 32]);
            $table->addColumn('connection_id', Types::GUID);
            $table->addColumn('organization_id', Types::GUID);
            $table->addColumn('snapshot_at', Types::DATETIMETZ_MUTABLE);
            $key = ['company_id', 'source', 'connection_id', 'organization_id'];
            if ('customer_invoice' === $name) {
                $table->addColumn('external_id', Types::GUID);
                $table->addColumn('invoice_date', Types::DATE_MUTABLE);
                $table->addColumn('cancelled', Types::BOOLEAN);
                $table->addColumn('payload', Types::JSONB);
                $table->addIndex(['company_id', 'source', 'connection_id', 'invoice_date'], 'idx_customer_invoice_period');
                $key[] = 'external_id';
            } else {
                foreach (['period_from', 'period_to'] as $field) {
                    $table->addColumn($field, Types::DATE_MUTABLE);
                    $key[] = $field;
                }
            }
            $table->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames(...$key)->create());
        }

        $schema->getTable('document_operations')->addForeignKeyConstraint('financial_responsibility_centers', ['responsibility_center_id'], ['id'], ['onDelete' => 'RESTRICT'], 'fk_doc_ops_responsibility_center');
        $schema->getTable('document_operations')->addIndex(['responsibility_center_id'], 'idx_doc_ops_responsibility_center');
        $schema->getTable('pl_daily_totals')->addForeignKeyConstraint('financial_responsibility_centers', ['responsibility_center_id'], ['id'], ['onDelete' => 'RESTRICT'], 'fk_pl_daily_responsibility_center');
        $schema->getTable('pl_daily_totals')->addIndex(['responsibility_center_id'], 'idx_pl_daily_responsibility_center');
        $schema->getTable('pl_daily_totals')->addUniqueIndex(['company_id', 'date', 'project_direction_id'], 'uniq_pl_daily_uncat_date_project_center', ['where' => '(pl_category_id IS NULL)']);
        $schema->getTable('pl_daily_totals')->addUniqueIndex(['company_id', 'pl_category_id', 'date', 'project_direction_id'], 'uniq_pl_daily_company_cat_date_project_center', ['where' => '(pl_category_id IS NOT NULL)']);
        $schema->getTable('documents')->addForeignKeyConstraint('financial_responsibility_centers', ['responsibility_center_id'], ['id'], ['onDelete' => 'RESTRICT'], 'fk_documents_responsibility_center');
        $schema->getTable('documents')->addIndex(['responsibility_center_id'], 'idx_documents_responsibility_center');
        // В БД оба uniq_pl_daily_* содержат ещё COALESCE(responsibility_center_id, '00000000-…'): NULL ЦФО — один ключ.
    }
}

<?php

declare(strict_types=1);

namespace App\Deals\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\Schema\SchemaExtension;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;

/**
 * Сделки: счётчик номеров сделок компании (DealNumberGenerator, DBAL).
 *
 * Объекты существуют в БД (миграции), но не выводятся из атрибутов сущностей; без этого описания
 * diff схемы предлагает их удалить. Устройство — {@see SchemaExtension}.
 */
final readonly class DealsSchemaExtension implements SchemaExtension
{
    public function extend(Schema $schema): void
    {
        $agreements = $schema->createTable('deal_amendments');
        foreach (['id', 'company_id', 'deal_id', 'actor_id'] as $name) {
            $agreements->addColumn($name, 'guid');
        }
        $agreements->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create());
        $agreements->addColumn('number', 'string', ['length' => 64]);
        $agreements->addColumn('signed_at', 'date_immutable');
        $agreements->addColumn('version', 'integer');
        foreach (['request', 'before_state', 'after_state'] as $name) {
            $agreements->addColumn($name, 'jsonb');
        }
        $agreements->addColumn('created_at', 'datetimetz_immutable', ['default' => 'clock_timestamp()']);
        $agreements->addUniqueIndex(['deal_id', 'company_id', 'version'], 'deal_amendment_version');
        $agreements->addUniqueIndex(['company_id', 'deal_id', 'number', 'signed_at'], 'deal_amendment_document');
        $agreements->addIndex(['company_id', 'deal_id', 'signed_at', 'version'], 'deal_amendment_date');
        $agreements->addForeignKeyConstraint('deals', ['deal_id'], ['id']);

        $changes = $schema->createTable('deal_corrections');
        $refunds = $schema->createTable('deal_refunds');
        foreach (['deal_corrections' => $changes, 'deal_refunds' => $refunds] as $tableName => $entry) {
            foreach (['id', 'company_id', 'deal_id', 'actor_id'] as $name) {
                $entry->addColumn($name, 'guid');
            }
            $entry->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create());
            $entry->addColumn('created_at', 'datetimetz_immutable', ['default' => 'clock_timestamp()']);
            $entry->addColumn('request', 'jsonb');
            foreach (['gross', 'vat'] as $name) {
                $entry->addColumn($name, 'decimal', ['precision' => 18, 'scale' => 2]);
            }
            $entry->addForeignKeyConstraint('deals', ['deal_id'], ['id']);
            $entry->addIndex(['deal_id', 'company_id'], $tableName.'_deal_id');
        }
        foreach (['finance_id', 'settlement_id', 'payable_item_id'] as $name) {
            $changes->addColumn($name, 'guid', ['notnull' => false]);
        }
        $changes->addColumn('counterparty_id', 'guid');
        $changes->addColumn('sale_id', 'guid');
        $changes->addColumn('signed_at', 'date_immutable');
        $changes->addColumn('number', 'string', ['length' => 64]);
        $changes->addColumn('lines', 'jsonb');
        $changes->addColumn('credits', 'jsonb');
        foreach (['debt_delta', 'payable', 'credit_used'] as $name) {
            $changes->addColumn($name, 'decimal', ['precision' => 18, 'scale' => 2]);
        }
        $changes->addUniqueIndex(['company_id', 'counterparty_id', 'number', 'signed_at'], 'deal_correction_number');
        $changes->addIndex(['sale_id', 'company_id'], 'deal_corrections_sale_id');
        $changes->addIndex(['payable_item_id', 'company_id'], 'deal_corrections_payable_item_id');
        $changes->addForeignKeyConstraint('deal_sales', ['sale_id'], ['id']);
        foreach (['cash_id', 'item_id', 'allocation_id'] as $name) {
            $refunds->addColumn($name, 'guid');
        }
        $refunds->addColumn('paid_at', 'date_immutable');
        $refunds->addUniqueIndex(['company_id', 'cash_id'], 'deal_refund_cash');
        $refunds->addIndex(['item_id', 'company_id'], 'deal_refunds_item_id');
        foreach (['payment_id' => 'deal_payments', 'correction_id' => 'deal_corrections'] as $name => $table) {
            $refunds->addColumn($name, 'guid', ['notnull' => false]);
            $refunds->addIndex([$name, 'company_id'], 'deal_refunds_'.$name);
            $refunds->addForeignKeyConstraint($table, [$name], ['id']);
        }

        $allocation = $schema->createTable('deal_cost_allocations');
        foreach (['id', 'company_id', 'deal_id', 'document_id', 'operation_id', 'actor_id'] as $name) {
            $allocation->addColumn($name, 'guid');
        }
        $allocation->addColumn('amount', 'decimal', ['precision' => 15, 'scale' => 2]);
        $allocation->addColumn('incurred_on', 'date_immutable');
        $allocation->addColumn('category', 'string', ['length' => 255]);
        $allocation->addColumn('supplier', 'text', ['notnull' => false]);
        $allocation->addColumn('number', 'string', ['length' => 255, 'notnull' => false]);
        $allocation->addColumn('created_at', 'datetimetz_immutable', ['default' => 'clock_timestamp()']);
        $allocation->addColumn('detached_at', 'datetimetz_immutable', ['notnull' => false]);
        $allocation->addColumn('detached_by', 'guid', ['notnull' => false]);
        $allocation->addColumn('reason', 'string', ['length' => 255, 'notnull' => false]);
        $allocation->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create());
        $allocation->addUniqueIndex(['company_id', 'operation_id', 'deal_id'], 'deal_cost_active', ['where' => '(detached_at IS NULL)']);
        $allocation->addIndex(['company_id', 'document_id'], 'deal_cost_by_document');
        $allocation->addIndex(['deal_id', 'company_id', 'incurred_on'], 'deal_cost_by_deal');
        $allocation->addForeignKeyConstraint('deals', ['deal_id'], ['id']);
        $table = $schema->createTable('deals_deal_sequence');
        $table->addColumn('company_id', 'guid');
        $table->addColumn('last_number', 'integer');
        $table->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('company_id')->create());
        $schema->getTable('deals_deal_sequence')->addForeignKeyConstraint('companies', ['company_id'], ['id'], ['onDelete' => 'CASCADE'], 'fk_deals_deal_sequence_company');

        $terms = $schema->createTable('deal_terms');
        $terms->addColumn('deal_id', 'guid');
        $terms->addColumn('company_id', 'guid');
        $terms->addColumn('contract_number', 'string', ['length' => 64, 'notnull' => false]);
        foreach (['contract_date', 'planned_date'] as $name) {
            $terms->addColumn($name, 'date_immutable', ['notnull' => false]);
        }
        foreach (['manager_id', 'project_id', 'center_id'] as $name) {
            $terms->addColumn($name, 'guid', ['notnull' => false]);
        }
        foreach (['payment_terms', 'comment'] as $name) {
            $terms->addColumn($name, 'text', ['notnull' => false]);
        }
        $terms->addColumn('version', 'integer');
        $terms->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('deal_id')->create());
        $terms->addIndex(['company_id', 'manager_id', 'project_id'], 'deal_terms_company');
        $terms->addForeignKeyConstraint('deals', ['deal_id'], ['id']);

        $sales = $schema->createTable('deal_sales');
        $payments = $schema->createTable('deal_payments');
        $schedule = $schema->createTable('deal_schedule');
        $offsets = $schema->createTable('deal_offsets');
        foreach ([$sales, $payments, $schedule, $offsets] as $entry) {
            $entry->addColumn('id', 'guid');
            $entry->addColumn('company_id', 'guid');
            $entry->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create());
            if ($entry !== $offsets) {
                $entry->addColumn('deal_id', 'guid');
                $entry->addColumn('actor_id', 'guid');
            }
        }
        foreach ([$sales, $payments] as $entry) {
            $entry->addColumn('created_at', 'datetimetz_immutable', ['default' => 'clock_timestamp()']);
            $entry->addColumn('settlement_id', 'guid', ['notnull' => $entry === $payments]);
            $entry->addColumn('item_id', 'guid', ['notnull' => $entry === $payments]);
        }

        $sales->addColumn('counterparty_id', 'guid');
        $sales->addColumn('kind', 'string', ['length' => 16]);
        $sales->addColumn('number', 'string', ['length' => 64]);
        foreach (['signed_at', 'recognized_at', 'tax_date', 'due_date'] as $name) {
            $sales->addColumn($name, 'date_immutable');
        }
        foreach (['gross', 'vat'] as $name) {
            $sales->addColumn($name, 'decimal', ['precision' => 15, 'scale' => 2]);
        }
        $sales->addColumn('finance_id', 'guid');
        $sales->addColumn('cost_document_id', 'guid', ['notnull' => false]);
        $sales->addColumn('request', 'jsonb');
        $sales->addColumn('cancelled_at', 'datetimetz_immutable', ['notnull' => false]);
        $sales->addColumn('cancelled_by', 'guid', ['notnull' => false]);
        $sales->addColumn('cancellation_reason', 'text', ['notnull' => false]);
        foreach (['finance_id', 'settlement_id', 'item_id', 'cost_document_id'] as $name) {
            $sales->addUniqueIndex([$name], 'deal_sales_'.$name.'_key');
        }
        $sales->addIndex(['deal_id'], 'deal_sale_deal');
        $sales->addColumn('breakdown', 'jsonb', ['notnull' => false]);
        $sales->addIndex(['company_id', 'deal_id', 'recognized_at'], 'deal_active_sales', [], ['where' => '(cancelled_at IS NULL)']);
        $sales->addUniqueIndex(['company_id', 'counterparty_id', 'kind', 'number', 'signed_at'], 'deal_sale_primary_document', ['where' => '(cancelled_at IS NULL)']);

        $amount = ['precision' => 18, 'scale' => 2];
        $payments->addColumn('cash_id', 'guid');
        $payments->addColumn('paid_at', 'date_immutable');
        $payments->addColumn('gross', 'decimal', $amount);
        $payments->addColumn('vat_rate', 'smallint', ['notnull' => false]);
        $payments->addColumn('unallocated', 'decimal', $amount + ['default' => '0']);
        $payments->addColumn('assigned_at', 'date_immutable', ['notnull' => false]);
        $payments->addColumn('distribution_hash', 'string', ['length' => 64, 'notnull' => false]);
        $payments->addColumn('source_gross', 'decimal', $amount + ['notnull' => false]);
        $payments->addColumn('reassigned', 'decimal', $amount + ['default' => '0']);
        $payments->addColumn('advance_vat', 'decimal', $amount);
        $payments->addColumn('detached_at', 'datetimetz_immutable', ['notnull' => false]);
        $payments->addColumn('detached_by', 'guid', ['notnull' => false]);
        $payments->addColumn('detach_reason', 'text', ['notnull' => false]);
        $payments->addIndex(['company_id', 'cash_id'], 'deal_payment_source', [], ['where' => '(detached_at IS NULL)']);
        $payments->addIndex(['company_id', 'item_id'], 'deal_payment_item', [], ['where' => '(detached_at IS NULL)']);
        $payments->addIndex(['deal_id'], 'deal_payment_parent');
        $payments->addIndex(['company_id', 'deal_id', 'paid_at'], 'deal_payment_deal');

        $offsets->addColumn('sale_id', 'guid');
        $offsets->addColumn('payment_id', 'guid');
        $offsets->addColumn('effective_at', 'date_immutable');
        $offsets->addColumn('gross', 'decimal', $amount);
        $offsets->addColumn('vat', 'decimal', $amount);
        $offsets->addColumn('reversed_at', 'datetimetz_immutable', ['notnull' => false]);
        $offsets->addIndex(['company_id', 'sale_id', 'payment_id'], 'deal_offset_pair');
        $offsets->addIndex(['payment_id'], 'deal_offset_payment');
        $offsets->addIndex(['sale_id'], 'deal_offset_sale');
        $offsets->addForeignKeyConstraint('deal_sales', ['sale_id'], ['id']);
        $offsets->addForeignKeyConstraint('deal_payments', ['payment_id'], ['id']);

        $schedule->addColumn('plan_id', 'guid');
        $schedule->addColumn('planned_at', 'date_immutable');
        $schedule->addColumn('gross', 'decimal', ['precision' => 14, 'scale' => 2]);
        $schedule->addColumn('category_id', 'guid');
        $schedule->addUniqueIndex(['plan_id'], 'deal_schedule_plan_id_key');
        $schedule->addIndex(['deal_id', 'company_id'], 'deal_schedule_deal');
        foreach ([$sales, $payments, $schedule] as $entry) {
            $entry->addForeignKeyConstraint('deals', ['deal_id'], ['id']);
        }
    }
}

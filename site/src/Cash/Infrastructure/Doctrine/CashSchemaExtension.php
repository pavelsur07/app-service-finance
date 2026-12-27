<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\Schema\SchemaExtension;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;

/**
 * ДДС: ключи на компанию, транзакцию и ЦФО у сущностей со строковыми ссылками, таблицы под DBAL.
 *
 * Объекты существуют в БД (миграции), но не выводятся из атрибутов сущностей; без этого описания
 * diff схемы предлагает их удалить. Устройство — {@see SchemaExtension}.
 */
final readonly class CashSchemaExtension implements SchemaExtension
{
    public function extend(Schema $schema): void
    {
        $decision = $schema->createTable('cash_refund_pl');
        foreach (['refund_id', 'company_id', 'actor_id', 'original_document_id', 'refund_document_id'] as $name) {
            $decision->addColumn($name, Types::GUID, ['notnull' => !str_ends_with($name, '_document_id')]);
        }
        $decision->addColumn('decision', Types::STRING, ['length' => 12]);
        $decision->addColumn('decided_at', Types::DATETIME_IMMUTABLE);
        $decision->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('refund_id')->create());
        $decision->addIndex(['company_id'], 'idx_cash_refund_pl_company');
        $decision->addIndex(['original_document_id'], 'idx_cash_refund_pl_original');
        $decision->addUniqueIndex(['refund_document_id'], 'cash_refund_pl_refund_document_id_key');
        $decision->addForeignKeyConstraint('cash_refund', ['refund_id'], ['refund_id'], ['onDelete' => 'RESTRICT']);
        $decision->addForeignKeyConstraint('companies', ['company_id'], ['id'], ['onDelete' => 'CASCADE']);
        foreach (['original_document_id', 'refund_document_id'] as $name) {
            $decision->addForeignKeyConstraint('documents', [$name], ['id'], ['onDelete' => 'RESTRICT']);
        }

        $refund = $schema->createTable('cash_refund');
        foreach (['company_id', 'original_id', 'refund_id'] as $name) {
            $refund->addColumn($name, Types::GUID);
        }
        $refund->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('refund_id')->create());
        $refund->addIndex(['company_id'], 'idx_cash_refund_company');
        $refund->addIndex(['original_id', 'company_id'], 'idx_cash_refund_original');
        foreach (['company_id' => 'companies', 'original_id' => 'cash_transaction', 'refund_id' => 'cash_transaction'] as $column => $target) {
            $refund->addForeignKeyConstraint($target, [$column], ['id'], ['onDelete' => 'CASCADE'], 'cash_refund_'.$column.'_fkey');
        }

        $history = $schema->createTable('payment_plan_change');
        foreach (['company_id', 'batch_id', 'plan_id', 'actor_id'] as $name) {
            $history->addColumn($name, Types::GUID);
        }
        $history->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $history->addColumn('old_date', Types::DATE_IMMUTABLE, ['notnull' => false]);
        $history->addColumn('new_date', Types::DATE_IMMUTABLE, ['notnull' => false]);
        $history->addColumn('previous', Types::JSON);
        $history->addColumn('version', Types::INTEGER);
        $history->addColumn('undone', Types::BOOLEAN, ['default' => false]);
        $history->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('company_id', 'batch_id', 'plan_id')->create());
        $history->addIndex(['company_id', 'actor_id', 'batch_id'], 'idx_payment_change_actor');
        $history->addIndex(['plan_id'], 'idx_payment_change_plan');
        $history->addForeignKeyConstraint('payment_plan', ['plan_id'], ['id'], ['onDelete' => 'CASCADE']);

        $run = $schema->createTable('cash_auto_rule_run');
        $run->addColumn('company_id', Types::GUID);
        $run->addColumn('id', Types::GUID);
        $run->addColumn('actor_id', Types::GUID);
        $run->addColumn('filters', Types::JSON);
        $run->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $run->addColumn('confirmed_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $run->addColumn('dispatch_failed', Types::BOOLEAN, ['default' => false]);
        $run->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('company_id', 'id')->create());
        $run->addForeignKeyConstraint('companies', ['company_id'], ['id'], ['onDelete' => 'CASCADE']);

        $item = $schema->createTable('cash_auto_rule_run_item');
        $item->addColumn('company_id', Types::GUID);
        $item->addColumn('run_id', Types::GUID);
        $item->addColumn('transaction_id', Types::GUID);
        $item->addColumn('occurred_at', Types::DATE_IMMUTABLE);
        $item->addColumn('currency', Types::STRING, ['length' => 3]);
        $item->addColumn('direction', Types::STRING, ['length' => 7]);
        $item->addColumn('amount', Types::DECIMAL, ['precision' => 18, 'scale' => 2]);
        $item->addColumn('fingerprint', Types::STRING, ['length' => 64, 'notnull' => false]);
        $item->addColumn('details', Types::JSON);
        $item->addColumn('status', Types::STRING, ['length' => 16]);
        $item->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('company_id', 'run_id', 'transaction_id')->create());
        $item->addForeignKeyConstraint('cash_auto_rule_run', ['company_id', 'run_id'], ['company_id', 'id'], ['onDelete' => 'CASCADE'], 'fk_cash_auto_rule_run_item');
        $item->addIndex(['company_id', 'run_id', 'status', 'transaction_id'], 'idx_cash_auto_rule_run_pending');
        $item->addIndex(['company_id', 'run_id', 'occurred_at', 'transaction_id'], 'idx_cash_auto_rule_run_page');

        $batch = $schema->createTable('cash_assignment_batch');
        foreach (['company_id', 'id', 'actor_id', 'category_id'] as $name) {
            $batch->addColumn($name, Types::GUID);
        }
        $batch->addColumn('category_name', Types::STRING, ['length' => 255]);
        $batch->addColumn('category_flow', Types::STRING, ['length' => 4]);
        $batch->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $batch->addColumn('confirm_key', Types::GUID, ['notnull' => false]);
        $batch->addColumn('confirmed_no', Types::INTEGER, ['notnull' => false]);
        $batch->addColumn('confirmed_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $batch->addColumn('undone_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $batch->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('company_id', 'id')->create());
        $batch->addUniqueIndex(['company_id', 'confirm_key'], 'uniq_cash_assignment_batch_key');
        $batch->addUniqueIndex(['company_id', 'confirmed_no'], 'uniq_cash_assignment_batch_no');
        $batch->addForeignKeyConstraint('companies', ['company_id'], ['id'], ['onDelete' => 'CASCADE'], 'fk_cash_assignment_batch_company');

        $batchItem = $schema->createTable('cash_assignment_batch_item');
        foreach (['company_id', 'batch_id', 'transaction_id'] as $name) {
            $batchItem->addColumn($name, Types::GUID);
        }
        $batchItem->addColumn('currency', Types::STRING, ['length' => 3]);
        $batchItem->addColumn('direction', Types::STRING, ['length' => 7]);
        $batchItem->addColumn('amount', Types::DECIMAL, ['precision' => 18, 'scale' => 2]);
        $batchItem->addColumn('fingerprint', Types::STRING, ['length' => 64]);
        $batchItem->addColumn('previous', Types::JSON, ['notnull' => false]);
        $batchItem->addColumn('after_fingerprint', Types::STRING, ['length' => 64, 'notnull' => false]);
        $batchItem->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('company_id', 'batch_id', 'transaction_id')->create());
        $batchItem->addIndex(['company_id', 'transaction_id'], 'idx_cash_assignment_batch_item_transaction');
        $batchItem->addForeignKeyConstraint('cash_assignment_batch', ['company_id', 'batch_id'], ['company_id', 'id'], ['onDelete' => 'CASCADE'], 'fk_cash_assignment_batch_item');

        $alias = $schema->createTable('cash_merchant_alias');
        $alias->addColumn('company_id', Types::GUID);
        $alias->addColumn('normalized_name', Types::STRING, ['length' => 160]);
        $alias->addColumn('display_name', Types::STRING, ['length' => 160]);
        $alias->addColumn('counterparty_id', Types::GUID);
        $alias->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('company_id', 'normalized_name', 'counterparty_id')->create());
        $alias->addForeignKeyConstraint('companies', ['company_id'], ['id'], ['onDelete' => 'CASCADE'], 'cash_merchant_alias_company_id_fkey');
        $alias->addForeignKeyConstraint('counterparty', ['counterparty_id'], ['id'], ['onDelete' => 'CASCADE'], 'cash_merchant_alias_counterparty_id_fkey');
        $alias->addIndex(['counterparty_id'], 'idx_cash_merchant_alias_counterparty');

        $decisions = $schema->createTable('cash_auto_rule_suggestion_decision');
        foreach (['company_id', 'transaction_id', 'rule_id', 'category_id', 'actor_user_id'] as $column) {
            $decisions->addColumn($column, Types::GUID);
        }
        $decisions->addColumn('revision', Types::INTEGER);
        $decisions->addColumn('outcome', Types::STRING, ['length' => 9]);
        $decisions->addColumn('decided_at', Types::DATETIME_IMMUTABLE);
        $decisions->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('company_id', 'transaction_id', 'rule_id', 'revision')->create());
        $decisions->addForeignKeyConstraint('companies', ['company_id'], ['id'], ['onDelete' => 'CASCADE'], 'cash_auto_rule_suggestion_decision_company_id_fkey');
        $decisions->addForeignKeyConstraint('cash_transaction', ['transaction_id'], ['id'], ['onDelete' => 'CASCADE'], 'cash_auto_rule_suggestion_decision_transaction_id_fkey');
        $decisions->addIndex(['transaction_id'], 'idx_cash_rule_suggestion_transaction');

        $observation = $schema->createTable('cash_auto_rule_observation');
        $observation->addColumn('company_id', Types::GUID);
        $observation->addColumn('started_at', Types::DATETIME_IMMUTABLE);
        $observation->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('company_id')->create());

        $evaluation = $schema->createTable('cash_auto_rule_evaluation');
        $evaluation->addColumn('company_id', Types::GUID);
        $evaluation->addColumn('transaction_id', Types::GUID);
        $evaluation->addColumn('observed_on', Types::DATE_IMMUTABLE);
        $evaluation->addColumn('matched_rules', Types::JSONB);
        $evaluation->addColumn('no_category_match', Types::BOOLEAN);
        $evaluation->addColumn('category_conflict', Types::BOOLEAN);
        $evaluation->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('company_id', 'transaction_id', 'observed_on')->create());
        $evaluation->addForeignKeyConstraint('companies', ['company_id'], ['id'], ['onDelete' => 'CASCADE'], 'cash_auto_rule_evaluation_company_id_fkey');
        $evaluation->addForeignKeyConstraint('cash_transaction', ['transaction_id'], ['id'], ['onDelete' => 'CASCADE'], 'cash_auto_rule_evaluation_transaction_id_fkey');
        $evaluation->addIndex(['company_id', 'observed_on', 'transaction_id'], 'idx_cash_rule_evaluation_period');
        $evaluation->addIndex(['transaction_id'], 'idx_cash_rule_evaluation_transaction');

        $conflicts = $schema->createTable('cash_auto_rule_category_conflict');
        $conflicts->addColumn('company_id', Types::GUID);
        $conflicts->addColumn('rule_id', Types::GUID);
        $conflicts->addColumn('revision', Types::INTEGER);
        $conflicts->addColumn('transaction_id', Types::GUID);
        $conflicts->addColumn('observed_at', Types::DATETIME_IMMUTABLE);
        $conflicts->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('company_id', 'rule_id', 'revision', 'transaction_id')->create());
        $conflicts->addIndex(['company_id', 'rule_id', 'observed_at'], 'idx_cash_rule_conflict_period');

        // Курсы ЦБ РФ: пишутся и читаются только через DBAL (FxRateStore), сущности нет.
        $fxRate = $schema->createTable('fx_rate');
        $fxRate->addColumn('currency', Types::STRING, ['length' => 3]);
        $fxRate->addColumn('rate_date', Types::DATE_IMMUTABLE);
        $fxRate->addColumn('rate', Types::DECIMAL, ['precision' => 18, 'scale' => 8]);
        $fxRate->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('currency', 'rate_date')->create());

        $schema->getTable('cash_category_suggestion')->addForeignKeyConstraint('cash_transaction', ['transaction_id'], ['id'], ['onDelete' => 'CASCADE'], 'fk_cash_category_suggestion_transaction');
        $schema->getTable('cash_category_suggestion')->addForeignKeyConstraint('companies', ['company_id'], ['id'], ['onDelete' => 'CASCADE'], 'fk_cash_category_suggestion_company');
        $schema->getTable('cash_transaction')->addForeignKeyConstraint('financial_responsibility_centers', ['responsibility_center_id'], ['id'], ['onDelete' => 'RESTRICT'], 'fk_cash_transaction_responsibility_center');
        $schema->getTable('cash_transaction')->addIndex(['responsibility_center_id'], 'idx_cash_transaction_responsibility_center');
        $schema->getTable('cash_transaction_auto_rule')->addForeignKeyConstraint('financial_responsibility_centers', ['responsibility_center_id'], ['id'], ['onDelete' => 'RESTRICT'], 'fk_ctar_responsibility_center');
        $schema->getTable('cash_transaction_auto_rule')->addIndex(['responsibility_center_id'], 'idx_ctar_responsibility_center');
        $schema->getTable('cash_categorization_task')->addForeignKeyConstraint('companies', ['company_id'], ['id'], ['onDelete' => 'CASCADE'], 'fk_cash_categorization_task_company');
        $schema->getTable('cash_category_ai_check')->addForeignKeyConstraint('companies', ['company_id'], ['id'], ['onDelete' => 'CASCADE'], 'fk_cash_category_ai_check_company');
        $schema->getTable('cash_category_ai_check')->addForeignKeyConstraint('cash_transaction', ['transaction_id'], ['id'], ['onDelete' => 'CASCADE'], 'fk_cash_category_ai_check_transaction');
        $schema->getTable('cash_category_review')->addForeignKeyConstraint('companies', ['company_id'], ['id'], ['onDelete' => 'CASCADE'], 'fk_cash_category_review_company');
        $schema->getTable('cash_category_review_item')->addForeignKeyConstraint('companies', ['company_id'], ['id'], ['onDelete' => 'CASCADE'], 'fk_cash_category_review_item_company');
        $schema->getTable('cash_category_review_item')->addForeignKeyConstraint('cash_transaction', ['transaction_id'], ['id'], ['onDelete' => 'CASCADE'], 'fk_cash_category_review_item_transaction');
        $schema->getTable('cash_category_review_item')->addForeignKeyConstraint('cash_category_review', ['review_id'], ['id'], ['onDelete' => 'CASCADE'], 'fk_cash_category_review_item_review');
        $schema->getTable('cash_category_review_setting')->addForeignKeyConstraint('companies', ['company_id'], ['id'], ['onDelete' => 'CASCADE'], 'fk_cash_category_review_setting_company');
        $schema->getTable('cash_ai_categorization_setting')->addForeignKeyConstraint('companies', ['company_id'], ['id'], ['onDelete' => 'CASCADE'], 'fk_cash_ai_categorization_setting_company');
    }
}

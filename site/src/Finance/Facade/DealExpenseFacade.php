<?php

declare(strict_types=1);

namespace App\Finance\Facade;

use App\Finance\Infrastructure\Query\FinanceSettlementSourceQuery;
use Doctrine\DBAL\Connection;

/**
 * Только рублёвые расходы с явным потоком, без системных начислений и сторно.
 *
 * @phpstan-type Expense array{document_id:string,operation_id:string,amount:string,incurred_on:string,number:?string,category:string,supplier:?string}
 */
final readonly class DealExpenseFacade
{
    public function __construct(private Connection $db, private FinanceSettlementSourceQuery $source)
    {
    }

    /** @return list<Expense> */
    public function search(string $companyId, string $query, int $page, ?string $operationId = null): array
    {
        $sql = <<<'SQL'
            SELECT d.id AS document_id,o.id AS operation_id,abs(o.amount) AS amount,d.date::date AS incurred_on,
                d.number,c.name AS category,coalesce(p.display_name,p.name) AS supplier
            FROM documents d JOIN document_operations o ON o.document_id=d.id
            JOIN pl_categories c ON c.company_id=d.company_id AND c.id=o.category_id
            LEFT JOIN counterparty p ON p.company_id=d.company_id AND p.id=coalesce(o.counterparty_id,d.counterparty_id)
            LEFT JOIN cash_transaction t ON t.company_id=d.company_id AND t.id=d.cash_transaction_id
            WHERE d.company_id=:company AND d.deleted_at IS NULL AND d.status='ACTIVE'
                AND (d.source IS NULL OR d.source='manual') AND d.type IN ('OTHER','OBLIGATIONS','CASHFLOW_EXPENSE','CASH')
                AND c.type='LEAF_INPUT' AND c.flow='EXPENSE' AND o.amount<>0
                AND (d.cash_transaction_id IS NULL OR (t.deleted_at IS NULL AND t.currency='RUB' AND t.direction='OUTFLOW' AND NOT t.is_transfer))
                AND NOT EXISTS (SELECT 1 FROM cash_refund r WHERE r.company_id=d.company_id AND t.id IN (r.original_id,r.refund_id))
                AND (CAST(:operation AS uuid) IS NULL OR o.id=:operation)
                AND strpos(lower(concat_ws(' ',d.number,d.description,c.name,p.name,p.display_name,o.comment)),lower(:query))>0
            ORDER BY d.date DESC,o.id LIMIT 51 OFFSET :offset
            SQL;
        /** @var list<Expense> $rows */
        $rows = $this->db->fetchAllAssociative($sql, ['company' => $companyId, 'query' => trim($query), 'operation' => $operationId, 'offset' => ($page - 1) * 50]);

        return $rows;
    }

    /** @return Expense */
    public function lock(string $companyId, string $documentId, string $operationId): array
    {
        $this->source->lockHeaderForUpdate($companyId, $documentId);
        $this->db->fetchOne('SELECT c.id FROM pl_categories c JOIN document_operations o ON o.category_id=c.id WHERE c.company_id=? AND o.document_id=? AND o.id=? FOR SHARE OF c', [$companyId, $documentId, $operationId]);
        $row = $this->search($companyId, '', 1, $operationId)[0] ?? null;
        if (null === $row || $row['document_id'] !== strtolower($documentId)) {
            throw new \DomainException('Строка недоступна. Выберите действующий расход ОПиУ вашей компании в рублях.');
        }

        return $row;
    }
}

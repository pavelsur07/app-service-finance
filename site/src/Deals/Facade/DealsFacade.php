<?php

declare(strict_types=1);

namespace App\Deals\Facade;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

final readonly class DealsFacade
{
    public function __construct(private Connection $db)
    {
    }

    public function assertCashAvailable(string $companyId, string $cashId): void
    {
        if ($this->db->fetchOne('SELECT 1 FROM deal_payments WHERE company_id=? AND cash_id=? AND detached_at IS NULL UNION ALL SELECT 1 FROM deal_refunds WHERE company_id=? AND cash_id=?', [$companyId, $cashId, $companyId, $cashId])) {
            throw new \DomainException('Платёж привязан к сделке. Выручка учитывается по реализации.');
        }
    }

    /**
     * Связи операций ДДС со сделками: ID действующих оплат и возвратов. Одну операцию можно разнести по нескольким сделкам.
     *
     * @param list<string> $cashIds
     *
     * @return array<string, list<string>> ID операции → ID связей по порядку
     */
    public function cashLinks(string $companyId, array $cashIds): array
    {
        $links = [];
        foreach ([] === $cashIds ? [] : $this->db->fetchAllAssociative(
            'SELECT cash_id, id FROM deal_payments WHERE company_id = :company AND cash_id IN (:ids) AND detached_at IS NULL UNION ALL SELECT cash_id, id FROM deal_refunds WHERE company_id = :company AND cash_id IN (:ids) ORDER BY id',
            ['company' => $companyId, 'ids' => $cashIds],
            ['ids' => ArrayParameterType::STRING],
        ) as $row) {
            $links[(string) $row['cash_id']][] = (string) $row['id'];
        }

        return $links;
    }

    public function assertUnallocatedCash(string $companyId, string $cashId): void
    {
        if ($this->db->fetchOne('SELECT 1 FROM documents d JOIN deal_cost_allocations a ON a.company_id=d.company_id AND a.document_id=d.id WHERE d.company_id=? AND d.cash_transaction_id=? AND a.detached_at IS NULL', [$companyId, $cashId])) {
            throw new \DomainException('Расход распределён по сделкам. Сначала снимите распределение.');
        }
    }

    public function assertFreeItem(string $companyId, string $itemId): void
    {
        if ($this->db->fetchOne('SELECT 1 FROM deal_payments WHERE company_id=? AND item_id=? AND detached_at IS NULL UNION ALL SELECT 1 FROM deal_sales WHERE company_id=? AND item_id=? AND cancelled_at IS NULL UNION ALL SELECT 1 FROM deal_corrections WHERE company_id=? AND payable_item_id=? UNION ALL SELECT 1 FROM deal_refunds WHERE company_id=? AND item_id=?', [$companyId, $itemId, $companyId, $itemId, $companyId, $itemId, $companyId, $itemId])) {
            throw new \DomainException('Измените взаиморасчёты через сделку.');
        }
    }

    public function activeSaleGross(string $companyId, string $financeId, string $partyId): ?string
    {
        $amount = $this->db->fetchOne('SELECT gross FROM deal_sales WHERE company_id=? AND finance_id=? AND counterparty_id=? AND cancelled_at IS NULL', [$companyId, $financeId, $partyId]);

        return false === $amount ? null : (string) $amount;
    }
}

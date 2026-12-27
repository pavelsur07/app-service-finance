<?php

declare(strict_types=1);

namespace App\Cash\Facade;

use App\Cash\Application\DTO\PaymentPlanDTO;
use App\Cash\Application\PaymentPlan\CreatePaymentPlanAction;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Enum\Transaction\CashflowCategoryStatus;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Company\Facade\CompanyFacade;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

final readonly class DealCalendar
{
    public function __construct(private CompanyFacade $companies, private Connection $db, private CashflowCategoryRepository $categories, private CreatePaymentPlanAction $create)
    {
    }

    /** @return list<array{id:string,name:string}> */
    public function categories(string $companyId): array
    {
        $items = [];
        $company = $this->companies->findById($companyId) ?? throw new \DomainException();
        foreach ($this->categories->findTreeByCompany($company) as $category) {
            if (CashflowCategoryStatus::ACTIVE === $category->getStatus() && PaymentPlanType::INFLOW === $category->getOperationType()) {
                $items[] = ['id' => (string) $category->getId(), 'name' => $category->getName()];
            }
        }

        return $items;
    }

    /**
     * @param list<string> $include
     *
     * @return list<array<string,mixed>>
     */
    public function payments(string $companyId, string $party, array $include = []): array
    {
        return $this->db->fetchAllAssociative(<<<'SQL'
            WITH receipts AS (
                SELECT id,occurred_at,amount FROM cash_transaction
                WHERE company_id=? AND counterparty_id=? AND direction='INFLOW' AND currency='RUB' AND deleted_at IS NULL AND NOT is_transfer
            )
            SELECT id,occurred_at,amount FROM receipts WHERE id IN (?) OR id IN (SELECT id FROM receipts ORDER BY occurred_at DESC,id LIMIT 100)
            ORDER BY occurred_at DESC,id
            SQL, [$companyId, $party, $include], [\Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::STRING, ArrayParameterType::STRING]);
    }

    /** @return list<array<string,mixed>> */
    public function outflows(string $companyId, string $party): array
    {
        return $this->db->fetchAllAssociative(<<<'SQL'
            SELECT t.id,t.occurred_at,t.amount FROM cash_transaction t
            WHERE t.company_id=? AND t.counterparty_id=? AND t.direction='OUTFLOW' AND t.currency='RUB'
              AND t.deleted_at IS NULL AND NOT t.is_transfer AND t.amount>0
              AND NOT EXISTS (SELECT 1 FROM cash_refund r WHERE r.company_id=t.company_id AND t.id IN (r.original_id,r.refund_id))
              AND NOT EXISTS (SELECT 1 FROM documents d WHERE d.company_id=t.company_id AND d.cash_transaction_id=t.id AND d.deleted_at IS NULL)
              AND NOT EXISTS (SELECT 1 FROM cash_transaction_split s WHERE s.company_id=t.company_id AND s.cash_transaction_id=t.id OFFSET 1)
              AND NOT EXISTS (SELECT 1 FROM settlement_source_links l WHERE l.company_id=t.company_id AND l.source_type='cash' AND l.source_id=t.id AND l.active_document_id IS NOT NULL)
            ORDER BY t.occurred_at DESC,t.id LIMIT 100
            SQL, [$companyId, $party]);
    }

    /** @param list<string> $ids
     * @return array<string,array<string,mixed>> */
    public function states(string $companyId, array $ids): array
    {
        return [] === $ids ? [] : $this->db->fetchAllAssociativeIndexed('SELECT id,status,expected_at,amount,currency,counterparty_id,cashflow_category_id FROM payment_plan WHERE company_id=? AND id IN (?)', [$companyId, $ids], [\Doctrine\DBAL\ParameterType::STRING, ArrayParameterType::STRING]);
    }

    public function add(string $companyId, string $party, string $id, string $categoryId, string $date, string $amount, string $number): void
    {
        $category = $this->categories->findOneByIdAndCompanyId($categoryId, $companyId);
        if (CashflowCategoryStatus::ACTIVE !== $category?->getStatus() || PaymentPlanType::INFLOW !== $category->getOperationType()) {
            throw new \DomainException('Выберите действующую статью поступления.');
        }
        $dto = new PaymentPlanDTO();
        $dto->idempotencyKey = $id;
        $dto->cashflowCategory = $category;
        $dto->plannedAt = new \DateTimeImmutable($date);
        $dto->expectedAt = $dto->plannedAt;
        $dto->amount = $amount;
        $dto->counterparty = $this->companies->findCounterpartyByIdAndCompany($party, $companyId) ?? throw new \DomainException('Выберите покупателя.');
        $dto->comment = 'Сделка № '.$number;
        ($this->create)($this->companies->findById($companyId) ?? throw new \DomainException(), $dto);
    }
}

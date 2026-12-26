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

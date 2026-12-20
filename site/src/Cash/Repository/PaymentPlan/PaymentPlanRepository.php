<?php

declare(strict_types=1);

namespace App\Cash\Repository\PaymentPlan;

use App\Cash\Domain\Identifier\CanonicalUuid;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Entity\PaymentPlan\PaymentRecurrenceRule;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\FiatCurrency;
use App\Cash\Enum\PaymentPlan\PaymentPlanStatus;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Company\Entity\Company;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

class PaymentPlanRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PaymentPlan::class);
    }

    /** @param array<string, string> $filters
     */
    public function calendarQuery(Company $company, \DateTimeImmutable $from, \DateTimeImmutable $to, array $filters): \Doctrine\ORM\QueryBuilder
    {
        $qb = $this->createQueryBuilder('plan')
            ->leftJoin('plan.moneyAccount', 'account')->addSelect('account')
            ->leftJoin('plan.cashflowCategory', 'category')->addSelect('category')
            ->leftJoin('plan.counterparty', 'counterparty')->addSelect('counterparty')
            ->andWhere('plan.company = :company')
            ->andWhere('plan.plannedAt BETWEEN :from AND :to')
            ->setParameter('company', $company)
            ->setParameter('from', $from, Types::DATE_IMMUTABLE)
            ->setParameter('to', $to, Types::DATE_IMMUTABLE)
            ->orderBy('plan.plannedAt', \SortDirection::Ascending)
            ->addOrderBy('plan.createdAt', \SortDirection::Ascending)
            ->addOrderBy('plan.id', \SortDirection::Ascending);

        if (!empty($filters['account_id'])) {
            $qb->andWhere('plan.moneyAccount = :accountId')
                ->setParameter('accountId', $filters['account_id']);
        }

        if (!empty($filters['category_id'])) {
            $qb->andWhere('plan.cashflowCategory = :categoryId')
                ->setParameter('categoryId', $filters['category_id']);
        }

        if (!empty($filters['counterparty_id'])) {
            $qb->andWhere('plan.counterparty = :counterpartyId')
                ->setParameter('counterpartyId', $filters['counterparty_id']);
        }

        if (!empty($filters['status'])) {
            $status = PaymentPlanStatus::tryFrom((string) $filters['status']);
            if ($status) {
                $qb->andWhere('plan.status = :status')
                    ->setParameter('status', $status);
            }
        }

        return $qb;
    }

    /**
     * Невалидный UUID — «не найдено», а не ошибка БД: id приходит из URL и формы.
     */
    public function findOneByIdAndCompanyId(string $id, string $companyId): ?PaymentPlan
    {
        if (!CanonicalUuid::isValid($id) || !CanonicalUuid::isValid($companyId)) {
            return null;
        }

        return $this->createQueryBuilder('plan')
            ->andWhere('plan.id = :id')
            ->andWhere('IDENTITY(plan.company) = :companyId')
            ->setParameter('id', $id)
            ->setParameter('companyId', $companyId)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return array<string, array{inflow: string, outflow: string, minimum: string}>
     */
    public function sumRubForecastByDay(Company $company, \DateTimeInterface $from, \DateTimeInterface $to, ?MoneyAccount $account = null): array
    {
        $qb = $this->createQueryBuilder('plan')
            ->select('plan.plannedAt AS plannedDate')
            ->addSelect(sprintf(
                "SUM(CASE WHEN plan.type = '%s' THEN plan.amount ELSE 0 END) AS inflow",
                PaymentPlanType::INFLOW->value
            ))
            ->addSelect(sprintf(
                "SUM(CASE WHEN plan.type = '%s' THEN plan.amount ELSE 0 END) AS outflow",
                PaymentPlanType::OUTFLOW->value
            ))
            ->addSelect(sprintf(
                "MIN(CASE WHEN plan.type <> '%s' AND (plan.plannedAt >= :from OR plan.type = 'OUTFLOW') THEN plan.amount ELSE NULL END) AS minimum",
                PaymentPlanType::TRANSFER->value
            ))
            ->leftJoin('plan.moneyAccount', 'account')
            ->where('plan.company = :company')
            ->andWhere('(plan.moneyAccount IS NULL OR (account.company = :company AND account.currency = :currency))')
            ->setParameter('currency', FiatCurrency::RUB->value)
            ->andWhere('plan.plannedAt <= :to')
            ->andWhere('plan.status IN (:statuses)')
            ->groupBy('plannedDate')
            ->orderBy('plannedDate', \SortDirection::Ascending)
            ->setParameter('company', $company)
            ->setParameter('from', \DateTimeImmutable::createFromInterface($from), Types::DATE_IMMUTABLE)
            ->setParameter('to', \DateTimeImmutable::createFromInterface($to), Types::DATE_IMMUTABLE)
            ->setParameter(
                'statuses',
                [
                    PaymentPlanStatus::DRAFT->value,
                    PaymentPlanStatus::PLANNED->value,
                    PaymentPlanStatus::APPROVED->value,
                ],
                ArrayParameterType::STRING
            );

        if (null !== $account) {
            $qb->andWhere('plan.moneyAccount = :account')
                ->setParameter('account', $account);
        }

        $rawResults = $qb->getQuery()->getArrayResult();

        $totals = [];
        foreach ($rawResults as $row) {
            $date = $row['plannedDate'];
            if ($date instanceof \DateTimeInterface) {
                $key = $date->format('Y-m-d');
            } else {
                $key = (string) $date;
            }

            $totals[$key] = [
                'inflow' => (string) $row['inflow'],
                'outflow' => (string) $row['outflow'],
                'minimum' => (string) ($row['minimum'] ?? '0'),
            ];
        }

        return $totals;
    }

    public function findTemplateForRecurrenceRuleAndCompanyId(PaymentRecurrenceRule $rule, string $companyId): ?PaymentPlan
    {
        return $this->createQueryBuilder('plan')
            ->where('plan.recurrenceRule = :rule')
            ->andWhere('IDENTITY(plan.company) = :companyId')
            ->setParameter('companyId', $companyId)
            ->orderBy('plan.plannedAt', \SortDirection::Ascending)
            ->setMaxResults(1)
            ->setParameter('rule', $rule)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function existsRecurrenceDuplicate(Company $company, PaymentRecurrenceRule $rule, \DateTimeInterface $plannedAt, string $amount, CashflowCategory $category): bool
    {
        $result = $this->createQueryBuilder('plan')
            ->select('1')
            ->where('plan.company = :company')
            ->andWhere('plan.recurrenceRule = :rule')
            ->andWhere('plan.plannedAt = :plannedAt')
            ->andWhere('plan.amount = :amount')
            ->andWhere('plan.cashflowCategory = :category')
            ->setMaxResults(1)
            ->setParameter('company', $company)
            ->setParameter('rule', $rule)
            ->setParameter('plannedAt', \DateTimeImmutable::createFromInterface($plannedAt), Types::DATE_IMMUTABLE)
            ->setParameter('amount', $amount)
            ->setParameter('category', $category)
            ->getQuery()
            ->getOneOrNullResult();

        return null !== $result;
    }

    /**
     * Строка плана компании под `FOR UPDATE` (до конца транзакции вызывающего) и проверка, что
     * план имеет статус PLANNED или APPROVED, сопоставления нет. Параллельное
     * сопоставление того же плана ждёт commit первого и видит его сопоставление.
     */
    public function lockIfAvailableForMatch(string $planId, string $companyId): bool
    {
        $connection = $this->getEntityManager()->getConnection();
        if (!$connection->isTransactionActive()) {
            throw new \LogicException('Payment plan match lock requires an active transaction.');
        }

        $status = $connection->fetchOne(
            'SELECT status FROM payment_plan WHERE id = :id AND company_id = :company_id FOR UPDATE',
            ['id' => $planId, 'company_id' => $companyId],
        );
        if (!\in_array($status, [PaymentPlanStatus::PLANNED->value, PaymentPlanStatus::APPROVED->value], true)) {
            return false;
        }

        return false === $connection->fetchOne(
            'SELECT 1 FROM payment_plan_match WHERE plan_id = :id',
            ['id' => $planId],
        );
    }
}

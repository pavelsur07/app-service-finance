<?php

declare(strict_types=1);

namespace App\Cash\Repository\PaymentPlan;

use App\Cash\Domain\Identifier\CanonicalUuid;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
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
            ->andWhere('((plan.moneyAccount IS NULL AND (plan.currency IS NULL OR plan.currency = :currency)) OR (account.company = :company AND account.currency = :currency))')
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

    public function hasFollowingInOtherCurrency(string $companyId, string $seedId, string $currency): bool
    {
        return false !== $this->getEntityManager()->getConnection()->fetchOne(<<<'SQL'
            SELECT 1 FROM payment_plan p
            JOIN payment_plan seed ON seed.recurrence_rule_id=p.recurrence_rule_id AND seed.company_id=p.company_id
            LEFT JOIN money_account a ON a.id=p.money_account_id AND a.company_id=p.company_id
            WHERE seed.company_id=? AND seed.id=? AND p.status NOT IN ('PAID','CANCELED')
              AND COALESCE(p.original_date,p.document_date) > COALESCE(seed.original_date,seed.document_date)
              AND COALESCE(a.currency,p.currency,'RUB') <> ?
            LIMIT 1
            SQL, [$companyId, $seedId, $currency]);
    }

    /** @return list<PaymentPlan> */
    public function recurringPlans(string $companyId): array
    {
        return $this->createQueryBuilder('p')
            ->join('p.recurrenceRule', 'r')->addSelect('r')
            ->where('IDENTITY(p.company) = :company AND IDENTITY(r.company) = :company AND r.active = true')
            ->setParameter('company', $companyId)
            ->addSelect('COALESCE(p.originalDate, p.documentDate) AS HIDDEN occurrenceDate')
            ->orderBy('occurrenceDate', \SortDirection::Ascending)
            ->addOrderBy('p.plannedAt', \SortDirection::Ascending)
            ->getQuery()->getResult();
    }

    /**
     * Строка плана компании под `FOR UPDATE` (до конца транзакции вызывающего) и проверка, что
     * план имеет статус PLANNED или APPROVED, сопоставления нет. Параллельное
     * сопоставление того же плана ждёт commit первого и видит его сопоставление. С $skipLocked
     * занятая другой транзакцией строка не ждётся, а считается недоступной (SKIP LOCKED).
     */
    public function lockIfAvailableForMatch(string $planId, string $companyId, bool $skipLocked = false): bool
    {
        $connection = $this->getEntityManager()->getConnection();
        if (!$connection->isTransactionActive()) {
            throw new \LogicException('Payment plan match lock requires an active transaction.');
        }

        $status = $connection->fetchOne(
            'SELECT status FROM payment_plan WHERE id = :id AND company_id = :company_id FOR UPDATE'.($skipLocked ? ' SKIP LOCKED' : ''),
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

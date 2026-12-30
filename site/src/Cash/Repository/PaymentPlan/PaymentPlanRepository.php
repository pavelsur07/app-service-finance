<?php

declare(strict_types=1);

namespace App\Cash\Repository\PaymentPlan;

use App\Cash\Domain\Identifier\CanonicalUuid;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Enum\PaymentPlan\PaymentPlanStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class PaymentPlanRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PaymentPlan::class);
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

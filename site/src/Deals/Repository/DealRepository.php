<?php

declare(strict_types=1);

namespace App\Deals\Repository;

use App\Company\Entity\Company;
use App\Deals\Api\Response\DealListResponse;
use App\Deals\Api\Response\DealRowResponse;
use App\Deals\Entity\Deal;
use App\Deals\Enum\DealStatus;
use App\Deals\Service\DealFilter;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use Ramsey\Uuid\UuidInterface;

/**
 * @extends ServiceEntityRepository<Deal>
 */
class DealRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Deal::class);
    }

    /**
     * @param list<string> $ids
     *
     * @return list<Deal>
     */
    public function paymentTargets(string $companyId, string $party, array $ids): array
    {
        return $this->createQueryBuilder('d')
            ->addSelect('i')
            ->leftJoin('d.items', 'i')
            ->andWhere('d.company = :company AND d.counterparty = :party AND d.id IN (:ids)')
            ->andWhere("d.status = 'confirmed' AND (d.currency IS NULL OR d.currency = 'RUB')")
            ->setParameter('company', $companyId)
            ->setParameter('party', $party)
            ->setParameter('ids', $ids)
            ->orderBy('d.id')
            ->getQuery()->getResult();
    }

    public function findOneByIdForCompany(UuidInterface $id, Company $company): ?Deal
    {
        return $this->createQueryBuilder('deal')
            ->andWhere('deal.id = :id')
            ->andWhere('deal.company = :company')
            ->setParameter('id', $id->toString())
            ->setParameter('company', $company)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findListForCompany(string $companyId, DealFilter $filter): DealListResponse
    {
        $db = $this->getEntityManager()->getConnection();
        $base = $db->createQueryBuilder()->from('deals', 'd')
            ->leftJoin('d', 'counterparty', 'c', 'c.id=d.counterparty_id AND c.company_id=d.company_id')
            ->where('d.company_id=:company')->setParameter('company', $companyId);
        if ($filter->dateFrom) {
            $base->andWhere('d.recognized_at>=:start')->setParameter('start', $filter->dateFrom, Types::DATE_IMMUTABLE);
        }
        if ($filter->dateTo) {
            $base->andWhere('d.recognized_at<=:endDate')->setParameter('endDate', $filter->dateTo, Types::DATE_IMMUTABLE);
        }
        if ($filter->channel) {
            $base->andWhere('d.channel=:channel')->setParameter('channel', $filter->channel->value);
        }
        if ('' !== $filter->q) {
            $base->andWhere("strpos(replace(lower(concat_ws(' ',d.number,d.title,c.display_name,c.name)),'ё','е'),replace(lower(:q),'ё','е'))>0")->setParameter('q', $filter->q);
        }
        $counts = array_fill_keys(array_column(DealStatus::cases(), 'value'), 0);
        $amount = $cost = '0.00';
        $groups = (clone $base)->select('d.status', 'count(*) AS n', 'sum(d.total_amount) AS amount', 'sum(d.total_direct_cost) AS cost')->groupBy('d.status')->fetchAllAssociative();
        foreach ($groups as $group) {
            $status = $group['status'];
            $counts[$status] = (int) $group['n'];
            if (DealStatus::CANCELLED->value !== $status && (null === $filter->status || $filter->status->value === $status)) {
                $amount = bcadd($amount, $group['amount'], 2);
                $cost = bcadd($cost, $group['cost'], 2);
            }
        }
        if ($filter->status) {
            $base->andWhere('d.status=:status')->setParameter('status', $filter->status->value);
        }
        $order = match ($filter->sort) {
            'amount' => 'd.total_amount',
            'margin' => 'd.total_amount-d.total_direct_cost',
            default => 'd.recognized_at',
        };
        $rows = $base->select('d.id,d.number,d.title,d.recognized_at,d.channel,d.status,d.total_amount,d.total_direct_cost,d.type',
            'c.id AS party_id,coalesce(c.display_name,c.name) AS party_name',
            '(SELECT count(*) FROM deal_items i WHERE i.deal_id=d.id) AS item_count')
            ->orderBy($order, 'asc' === $filter->dir ? 'ASC' : 'DESC')->addOrderBy('d.created_at', 'DESC')->addOrderBy('d.id', 'DESC')
            ->setFirstResult(($filter->page - 1) * $filter->limit)->setMaxResults($filter->limit)->fetchAllAssociative();

        return new DealListResponse(array_map(DealRowResponse::fromRow(...), array_values($rows)),
            $filter->status ? $counts[$filter->status->value] : array_sum($counts), $filter->page, $filter->limit,
            ['amount' => $amount, 'directCost' => $cost, 'margin' => bcsub($amount, $cost, 2)], $counts);
    }
}

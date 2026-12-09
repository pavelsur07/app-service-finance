<?php

declare(strict_types=1);

namespace App\Cash\Repository\Review;

use App\Cash\Entity\Review\CashCategoryReview;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Webmozart\Assert\Assert;

/**
 * @extends ServiceEntityRepository<CashCategoryReview>
 */
final class CashCategoryReviewRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CashCategoryReview::class);
    }

    public function findLastClosed(string $companyId): ?CashCategoryReview
    {
        Assert::uuid($companyId);

        return $this->findOneBy(['companyId' => $companyId], ['periodTo' => 'DESC']);
    }

    public function findOneForCompany(string $companyId, string $id): ?CashCategoryReview
    {
        Assert::uuid($companyId);

        return $this->findOneBy(['companyId' => $companyId, 'id' => $id]);
    }

    /** @return list<CashCategoryReview> */
    public function findRecent(string $companyId, int $limit): array
    {
        Assert::uuid($companyId);

        return $this->findBy(['companyId' => $companyId], ['periodTo' => 'DESC'], $limit);
    }
}

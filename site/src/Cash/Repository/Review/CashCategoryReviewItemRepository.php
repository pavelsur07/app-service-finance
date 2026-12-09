<?php

declare(strict_types=1);

namespace App\Cash\Repository\Review;

use App\Cash\Entity\Review\CashCategoryReviewItem;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Webmozart\Assert\Assert;

/**
 * @extends ServiceEntityRepository<CashCategoryReviewItem>
 */
final class CashCategoryReviewItemRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CashCategoryReviewItem::class);
    }

    public function findOpenForTransaction(string $companyId, string $transactionId): ?CashCategoryReviewItem
    {
        Assert::uuid($companyId);

        return $this->findOneBy(['companyId' => $companyId, 'transactionId' => $transactionId, 'reviewId' => null]);
    }

    /** @return list<CashCategoryReviewItem> */
    public function findOpen(string $companyId): array
    {
        Assert::uuid($companyId);

        return $this->findBy(['companyId' => $companyId, 'reviewId' => null]);
    }
}

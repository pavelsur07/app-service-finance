<?php

declare(strict_types=1);

namespace App\Cash\Repository\Review;

use App\Cash\Entity\Review\CashCategoryReviewSetting;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Webmozart\Assert\Assert;

/**
 * @extends ServiceEntityRepository<CashCategoryReviewSetting>
 */
final class CashCategoryReviewSettingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CashCategoryReviewSetting::class);
    }

    public function findForCompany(string $companyId): ?CashCategoryReviewSetting
    {
        Assert::uuid($companyId);

        return $this->find($companyId);
    }
}

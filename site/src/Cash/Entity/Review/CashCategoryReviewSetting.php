<?php

declare(strict_types=1);

namespace App\Cash\Entity\Review;

use App\Cash\Repository\Review\CashCategoryReviewSettingRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Webmozart\Assert\Assert;

/**
 * Порог существенности проверки статей ДДС, заданный вручную. Нет строки или порог пустой —
 * порог рассчитывается от оборота компании.
 */
#[ORM\Entity(repositoryClass: CashCategoryReviewSettingRepository::class)]
#[ORM\Table(name: 'cash_category_review_setting')]
class CashCategoryReviewSetting
{
    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    private string $companyId;

    #[ORM\Column(type: Types::DECIMAL, precision: 18, scale: 2, nullable: true)]
    private ?string $materialityThreshold = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(type: Types::GUID, nullable: true)]
    private ?string $updatedByUserId = null;

    public function __construct(string $companyId, \DateTimeImmutable $createdAt)
    {
        Assert::uuid($companyId);
        $this->companyId = $companyId;
        $this->updatedAt = $createdAt;
    }

    /**
     * @param string|null $threshold сумма в рублях больше нуля; null — считать от оборота
     */
    public function changeMaterialityThreshold(?string $threshold, string $userId, \DateTimeImmutable $at): void
    {
        if (null !== $threshold) {
            Assert::numeric($threshold);
            Assert::true(bccomp($threshold, '0', 2) > 0, 'Порог существенности должен быть больше нуля.');
            $threshold = bcadd($threshold, '0', 2);
        }
        Assert::uuid($userId);
        $this->materialityThreshold = $threshold;
        $this->updatedByUserId = $userId;
        $this->updatedAt = $at;
    }

    public function getCompanyId(): string
    {
        return $this->companyId;
    }

    public function getMaterialityThreshold(): ?string
    {
        return $this->materialityThreshold;
    }
}

<?php

declare(strict_types=1);

namespace App\Cash\Entity\Review;

use App\Cash\Enum\Review\CashCategoryMaterialitySource;
use App\Cash\Repository\Review\CashCategoryReviewRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Webmozart\Assert\Assert;

/**
 * Закрытая проверка статей ДДС: кто, когда, за какой период, с каким порогом и итогами.
 *
 * Период — календарный месяц (до 12.2026 — произвольный, с конца прошлой проверки). Unique (`company_id`, `period_from`)
 * не даёт закрыть один период дважды (повтор формы, две вкладки).
 */
#[ORM\Entity(repositoryClass: CashCategoryReviewRepository::class)]
#[ORM\Table(name: 'cash_category_review')]
#[ORM\UniqueConstraint(name: 'uniq_cash_category_review_period', columns: ['company_id', 'period_from'])]
#[ORM\Index(name: 'idx_cash_category_review_company_closed', columns: ['company_id', 'closed_at'])]
class CashCategoryReview
{
    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    private string $id;

    #[ORM\Column(type: Types::GUID)]
    private string $companyId;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $periodFrom;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $periodTo;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $closedAt;

    #[ORM\Column(type: Types::GUID)]
    private string $closedByUserId;

    #[ORM\Column(type: Types::DECIMAL, precision: 18, scale: 2, nullable: true)]
    private ?string $materialityThreshold;

    #[ORM\Column(length: 16, enumType: CashCategoryMaterialitySource::class)]
    private CashCategoryMaterialitySource $materialitySource;

    #[ORM\Column(type: Types::INTEGER)]
    private int $checkedCount;

    #[ORM\Column(type: Types::INTEGER)]
    private int $correctedCount;

    #[ORM\Column(type: Types::INTEGER)]
    private int $selfCheckedCount;

    public function __construct(
        string $id,
        string $companyId,
        \DateTimeImmutable $periodFrom,
        \DateTimeImmutable $periodTo,
        string $closedByUserId,
        \DateTimeImmutable $closedAt,
        ?string $materialityThreshold,
        CashCategoryMaterialitySource $materialitySource,
        int $checkedCount,
        int $correctedCount,
        int $selfCheckedCount,
    ) {
        Assert::uuid($id);
        Assert::uuid($companyId);
        Assert::uuid($closedByUserId);
        Assert::true($periodFrom < $periodTo, 'Период проверки пуст.');
        Assert::greaterThanEq($checkedCount, 0);
        Assert::range($correctedCount, 0, $checkedCount);
        Assert::range($selfCheckedCount, 0, $checkedCount);
        Assert::same(null === $materialityThreshold, CashCategoryMaterialitySource::TOP === $materialitySource);

        $this->id = $id;
        $this->companyId = $companyId;
        $this->periodFrom = $periodFrom;
        $this->periodTo = $periodTo;
        $this->closedByUserId = $closedByUserId;
        $this->closedAt = $closedAt;
        $this->materialityThreshold = $materialityThreshold;
        $this->materialitySource = $materialitySource;
        $this->checkedCount = $checkedCount;
        $this->correctedCount = $correctedCount;
        $this->selfCheckedCount = $selfCheckedCount;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getCompanyId(): string
    {
        return $this->companyId;
    }

    public function getPeriodFrom(): \DateTimeImmutable
    {
        return $this->periodFrom;
    }

    public function getPeriodTo(): \DateTimeImmutable
    {
        return $this->periodTo;
    }

    public function getClosedAt(): \DateTimeImmutable
    {
        return $this->closedAt;
    }

    public function getClosedByUserId(): string
    {
        return $this->closedByUserId;
    }

    public function getMaterialityThreshold(): ?string
    {
        return $this->materialityThreshold;
    }

    public function getMaterialitySource(): CashCategoryMaterialitySource
    {
        return $this->materialitySource;
    }

    public function getCheckedCount(): int
    {
        return $this->checkedCount;
    }

    public function getCorrectedCount(): int
    {
        return $this->correctedCount;
    }

    public function getSelfCheckedCount(): int
    {
        return $this->selfCheckedCount;
    }
}

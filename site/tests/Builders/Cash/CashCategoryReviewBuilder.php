<?php

declare(strict_types=1);

namespace App\Tests\Builders\Cash;

use App\Cash\Entity\Review\CashCategoryReview;
use App\Cash\Enum\Review\CashCategoryMaterialitySource;

final class CashCategoryReviewBuilder
{
    public const DEFAULT_ID = '0193a000-0000-7000-8000-000000000001';

    private string $id = self::DEFAULT_ID;
    private string $companyId = CashCategoryReviewItemBuilder::DEFAULT_COMPANY_ID;
    private \DateTimeImmutable $periodFrom;
    private \DateTimeImmutable $periodTo;
    private int $checked = 0;
    private int $corrected = 0;

    private function __construct()
    {
        $this->periodFrom = new \DateTimeImmutable('2026-11-24 12:00:00');
        $this->periodTo = new \DateTimeImmutable('2026-12-01 12:00:00');
    }

    public static function aReview(): self
    {
        return new self();
    }

    public function withId(string $id): self
    {
        $clone = clone $this;
        $clone->id = $id;

        return $clone;
    }

    public function forCompanyId(string $companyId): self
    {
        $clone = clone $this;
        $clone->companyId = $companyId;

        return $clone;
    }

    public function forPeriod(\DateTimeImmutable $from, \DateTimeImmutable $to): self
    {
        $clone = clone $this;
        $clone->periodFrom = $from;
        $clone->periodTo = $to;

        return $clone;
    }

    public function withCounts(int $checked, int $corrected): self
    {
        $clone = clone $this;
        $clone->checked = $checked;
        $clone->corrected = $corrected;

        return $clone;
    }

    public function build(): CashCategoryReview
    {
        return new CashCategoryReview(
            $this->id,
            $this->companyId,
            $this->periodFrom,
            $this->periodTo,
            CashCategoryReviewItemBuilder::DEFAULT_USER_ID,
            $this->periodTo,
            null,
            CashCategoryMaterialitySource::TOP,
            $this->checked,
            $this->corrected,
            0,
        );
    }
}

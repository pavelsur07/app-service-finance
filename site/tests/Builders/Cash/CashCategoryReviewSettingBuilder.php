<?php

declare(strict_types=1);

namespace App\Tests\Builders\Cash;

use App\Cash\Entity\Review\CashCategoryReviewSetting;

final class CashCategoryReviewSettingBuilder
{
    private string $companyId = CashCategoryReviewItemBuilder::DEFAULT_COMPANY_ID;
    private ?string $threshold = null;

    private function __construct()
    {
    }

    public static function aSetting(): self
    {
        return new self();
    }

    public function forCompanyId(string $companyId): self
    {
        $clone = clone $this;
        $clone->companyId = $companyId;

        return $clone;
    }

    public function withThreshold(?string $threshold): self
    {
        $clone = clone $this;
        $clone->threshold = $threshold;

        return $clone;
    }

    public function build(): CashCategoryReviewSetting
    {
        $setting = new CashCategoryReviewSetting($this->companyId, new \DateTimeImmutable('2026-12-01 12:00:00'));
        $setting->changeMaterialityThreshold($this->threshold, CashCategoryReviewItemBuilder::DEFAULT_USER_ID, new \DateTimeImmutable('2026-12-01 12:00:00'));

        return $setting;
    }
}

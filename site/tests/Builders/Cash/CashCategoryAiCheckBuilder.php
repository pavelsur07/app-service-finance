<?php

declare(strict_types=1);

namespace App\Tests\Builders\Cash;

use App\Cash\Entity\Review\CashCategoryAiCheck;

final class CashCategoryAiCheckBuilder
{
    private string $transactionId = '01930000-0000-7000-8000-00000000c001';
    private string $companyId = CashCategoryReviewItemBuilder::DEFAULT_COMPANY_ID;
    private \DateTimeImmutable $requestedAt;

    private function __construct()
    {
        $this->requestedAt = new \DateTimeImmutable('2026-12-01 12:00:00');
    }

    public static function aCheck(): self
    {
        return new self();
    }

    public function forTransactionId(string $transactionId): self
    {
        $clone = clone $this;
        $clone->transactionId = $transactionId;

        return $clone;
    }

    public function forCompanyId(string $companyId): self
    {
        $clone = clone $this;
        $clone->companyId = $companyId;

        return $clone;
    }

    public function requestedAt(\DateTimeImmutable $at): self
    {
        $clone = clone $this;
        $clone->requestedAt = $at;

        return $clone;
    }

    public function build(): CashCategoryAiCheck
    {
        return new CashCategoryAiCheck(
            $this->transactionId,
            $this->companyId,
            '01930000-0000-7000-8000-00000000c002',
            '01930000-0000-7000-8000-00000000c003',
            CashCategoryReviewItemBuilder::DEFAULT_USER_ID,
            $this->requestedAt,
        );
    }
}

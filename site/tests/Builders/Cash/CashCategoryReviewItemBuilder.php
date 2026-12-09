<?php

declare(strict_types=1);

namespace App\Tests\Builders\Cash;

use App\Cash\Entity\Review\CashCategoryReviewItem;
use App\Cash\Enum\Review\CashCategoryReviewItemKind;
use App\Cash\Enum\Review\CashCategoryReviewReason;
use App\Cash\Enum\Review\CashCategorySource;

final class CashCategoryReviewItemBuilder
{
    public const DEFAULT_COMPANY_ID = CashCategorySuggestionBuilder::DEFAULT_COMPANY_ID;
    public const DEFAULT_TRANSACTION_ID = '11111111-2222-4333-8444-555555555555';
    public const DEFAULT_USER_ID = '99999999-8888-4777-8666-555555555555';
    public const DEFAULT_CATEGORY_ID = '44444444-5555-4666-8777-888888888888';

    private string $companyId = self::DEFAULT_COMPANY_ID;
    private string $transactionId = self::DEFAULT_TRANSACTION_ID;
    private CashCategoryReviewItemKind $kind = CashCategoryReviewItemKind::SAMPLE;
    /** @var list<CashCategoryReviewReason> */
    private array $reasons = [];
    private CashCategorySource $source = CashCategorySource::MANUAL;
    private string $categoryBeforeId = self::DEFAULT_CATEGORY_ID;
    private string $categoryAfterId = self::DEFAULT_CATEGORY_ID;
    private ?string $reviewId = null;

    private function __construct()
    {
    }

    public static function anItem(): self
    {
        return new self();
    }

    public function forCompanyId(string $companyId): self
    {
        $clone = clone $this;
        $clone->companyId = $companyId;

        return $clone;
    }

    public function forTransactionId(string $transactionId): self
    {
        $clone = clone $this;
        $clone->transactionId = $transactionId;

        return $clone;
    }

    public function fromSource(CashCategorySource $source): self
    {
        $clone = clone $this;
        $clone->source = $source;

        return $clone;
    }

    /** @param list<CashCategoryReviewReason> $reasons */
    public function inQueue(array $reasons): self
    {
        $clone = clone $this;
        $clone->kind = CashCategoryReviewItemKind::QUEUE;
        $clone->reasons = $reasons;

        return $clone;
    }

    public function corrected(string $categoryAfterId): self
    {
        $clone = clone $this;
        $clone->categoryAfterId = $categoryAfterId;

        return $clone;
    }

    public function inReview(string $reviewId): self
    {
        $clone = clone $this;
        $clone->reviewId = $reviewId;

        return $clone;
    }

    public function build(): CashCategoryReviewItem
    {
        $item = new CashCategoryReviewItem(
            $this->companyId,
            $this->transactionId,
            $this->kind,
            $this->reasons,
            $this->source,
            $this->categoryBeforeId,
            $this->categoryAfterId,
            false,
            self::DEFAULT_USER_ID,
            new \DateTimeImmutable('2026-12-01 12:00:00'),
        );
        if (null !== $this->reviewId) {
            $item->attachTo($this->reviewId);
        }

        return $item;
    }
}

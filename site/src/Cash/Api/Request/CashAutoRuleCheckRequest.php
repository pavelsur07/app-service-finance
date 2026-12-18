<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use App\Cash\Application\DTO\CashTransactionAutoRulePreviewFilter;
use App\Cash\Exception\CashAutoRuleFilterException;

/** Период и лимит проверки правила (GET /api/cash/auto-rules/{id}/check) — имена как у страницы. */
final readonly class CashAutoRuleCheckRequest
{
    public function __construct(
        /** Y-m-d, по умолчанию сегодня минус 6 месяцев. */
        public ?string $dateFrom = null,
        /** Y-m-d, по умолчанию сегодня. */
        public ?string $dateTo = null,
        /** 10…200, по умолчанию 200. */
        public ?string $limit = null,
    ) {
    }

    /** Те же проверки и тексты, что у страницы; ошибка — 422 вместо страницы с кодом 400. */
    public function filter(): CashTransactionAutoRulePreviewFilter
    {
        $today = new \DateTimeImmutable('today');
        try {
            return CashTransactionAutoRulePreviewFilter::fromStrings(
                $this->dateFrom ?? $today->modify('-6 months')->format('Y-m-d'),
                $this->dateTo ?? $today->format('Y-m-d'),
                $this->limit ?? '200',
            );
        } catch (\InvalidArgumentException $exception) {
            throw new CashAutoRuleFilterException($exception->getMessage(), $exception);
        }
    }
}

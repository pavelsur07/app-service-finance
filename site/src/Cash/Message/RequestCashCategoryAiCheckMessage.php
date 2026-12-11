<?php

declare(strict_types=1);

namespace App\Cash\Message;

/**
 * Запросить ИИ-перепроверку статей за месяц (`Y-m`).
 */
final readonly class RequestCashCategoryAiCheckMessage
{
    public function __construct(
        public string $companyId,
        public string $month,
        public string $userId,
    ) {
    }
}

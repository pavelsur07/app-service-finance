<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

/**
 * Сколько раз люди компании относили контрагента операции (то же направление) в статью — запись истории
 * контрагента во входе categorize_transactions (`operations[].history`).
 */
final readonly class CashCategorizationHistoryItem
{
    public function __construct(
        public string $categoryId,
        public int $count,
        public \DateTimeImmutable $lastDate,
    ) {
    }
}

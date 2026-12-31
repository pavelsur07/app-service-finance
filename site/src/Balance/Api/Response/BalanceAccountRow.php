<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

/** Счёт учёта в дереве. */
final readonly class BalanceAccountRow
{
    /**
     * @param string $balance     остаток в минимальных единицах валюты книги
     * @param bool   $hasPostings есть проведённые движения: статья и правило минуса закреплены
     * @param bool   $deletable   ни один документ, включая черновики, на счёт не ссылался
     */
    public function __construct(
        public string $id,
        public string $articleId,
        public string $name,
        public string $code,
        public bool $allowNegative,
        public bool $archived,
        public string $balance,
        public bool $hasPostings,
        public bool $deletable,
    ) {
    }

    /** @param array<string, mixed> $row строка `LedgerQuery::accounts(..., withUsage: true)` */
    public static function of(array $row): self
    {
        return new self(
            (string) $row['id'],
            (string) $row['article_id'],
            (string) $row['name'],
            (string) $row['code'],
            (bool) $row['allow_negative'],
            (bool) $row['is_archived'],
            (string) $row['balance'],
            (bool) $row['has_postings'],
            (bool) $row['deletable'],
        );
    }
}

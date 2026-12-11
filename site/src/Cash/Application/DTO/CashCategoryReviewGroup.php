<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

use App\Cash\Enum\Review\CashCategoryReviewReason;
use App\Cash\Enum\Transaction\CashDirection;

/**
 * Нерешённые строки проверки одного контрагента с одной статьёй: их решают одним вердиктом.
 */
final readonly class CashCategoryReviewGroup
{
    /** Исправление операции пересчитывает остатки счёта по дням — пачка в одной транзакции ограничена. */
    public const MAX_OPERATIONS = 50;

    /**
     * @param non-empty-list<CashCategoryReviewRow> $rows операции ближайшего вердикта, не больше {@see MAX_OPERATIONS}
     * @param int $count всего нерешённых операций группы
     * @param string $amount их сумма
     */
    private function __construct(public array $rows, public int $count, public string $amount)
    {
    }

    /**
     * @param list<CashCategoryReviewRow> $rows
     *
     * @return list<self> от самой большой
     */
    public static function fromRows(array $rows): array
    {
        $byKey = [];
        foreach ($rows as $row) {
            if (null !== $row->counterpartyId && !$row->multiSplit && !$row->isDecided()) {
                $byKey[implode('|', [$row->counterpartyId, $row->categoryId ?? '', $row->direction->value, $row->currency])][] = $row;
            }
        }
        $groups = [];
        foreach ($byKey as $members) {
            if (\count($members) > 1) {
                $amount = array_reduce($members, static fn (string $sum, CashCategoryReviewRow $row): string => bcadd($sum, $row->amount, 2), '0');
                $groups[] = new self(\array_slice($members, 0, self::MAX_OPERATIONS), \count($members), $amount);
            }
        }
        usort($groups, static fn (self $a, self $b): int => $b->count <=> $a->count);

        return $groups;
    }

    public function first(): CashCategoryReviewRow
    {
        return $this->rows[0];
    }

    /** @return list<CashCategoryReviewReason> причины операций ближайшего вердикта */
    public function reasons(): array
    {
        $reasons = [];
        foreach ($this->rows as $row) {
            foreach ($row->reasons as $reason) {
                $reasons[$reason->value] = $reason;
            }
        }

        return array_values($reasons);
    }

    public function isInflow(): bool
    {
        return CashDirection::INFLOW === $this->first()->direction;
    }

    /**
     * Статьи «в один клик», общие для всех операций ближайшего вердикта; уверенность у них разная — без неё.
     *
     * @param array<string, true> $selectable ID статей, которые можно выбрать
     *
     * @return list<CashCategoryReviewSuggestion>
     */
    public function suggestions(array $selectable): array
    {
        $common = null;
        foreach ($this->rows as $row) {
            $own = [];
            foreach ($row->suggestions($selectable) as $suggestion) {
                $known = $common[$suggestion->categoryId] ?? null;
                if (null !== $common && null === $known) {
                    continue;
                }
                $own[$suggestion->categoryId] = new CashCategoryReviewSuggestion(
                    $suggestion->categoryId,
                    $suggestion->categoryName,
                    $suggestion->fromAi && (null === $known || $known->fromAi),
                    $suggestion->usual && (null === $known || $known->usual),
                );
            }
            $common = $own;
        }

        return array_values(array_filter($common ?? [], static fn (CashCategoryReviewSuggestion $s): bool => $s->fromAi || $s->usual));
    }

    /** @return array<string, string> версия статьи, которую видит проверяющий, по ID операции */
    public function seen(): array
    {
        $seen = [];
        foreach ($this->rows as $row) {
            $seen[$row->transactionId] = $row->categoryVersion();
        }

        return $seen;
    }
}

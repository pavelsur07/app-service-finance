<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

use App\Cash\Enum\Review\CashCategoryReviewItemKind;
use App\Cash\Enum\Review\CashCategoryReviewReason;
use App\Cash\Enum\Review\CashCategoryReviewVerdict;
use App\Cash\Enum\Review\CashCategorySource;
use App\Cash\Enum\Transaction\CashDirection;

/**
 * Строка экрана проверки статей ДДС: операция, кто поставил статью, что думает ИИ, чем она подозрительна.
 */
final readonly class CashCategoryReviewRow
{
    /**
     * @param list<CashCategoryReviewReason> $reasons
     */
    public function __construct(
        public string $transactionId,
        public \DateTimeImmutable $occurredAt,
        public string $amount,
        public string $currency,
        public CashDirection $direction,
        public ?string $description,
        public ?string $counterpartyId,
        public ?string $counterpartyName,
        public ?string $categoryId,
        public ?string $categoryName,
        public bool $multiSplit,
        public CashCategorySource $source,
        /** Кто последним ставил статью вручную или принял подсказку ИИ — для пометки «проверил сам себя». */
        public ?string $categoryActorUserId,
        public ?string $aiCategoryName,
        public ?int $aiConfidencePercent,
        public ?string $usualCategoryName,
        public CashCategoryReviewItemKind $kind,
        public array $reasons,
        /** Действующий вердикт: есть и статья с тех пор не менялась. */
        public ?CashCategoryReviewVerdict $verdict,
        /** Время последней записи истории статьи или разбивки (с микросекундами). */
        public ?string $categoryChangedAt = null,
        public ?string $aiCategoryId = null,
        public ?string $usualCategoryId = null,
        /** Время решения незакрытой проверки (с микросекундами), в том числе уже не действующего. */
        public ?string $decidedAt = null,
    ) {
    }

    /**
     * Версия того, что видит проверяющий: статья, последняя запись её истории (смена состава мультиразбивки
     * `categoryId` не меняет, но пишет историю), контрагент и сумма — по ним операция попала в группу.
     */
    public function categoryVersion(): string
    {
        return implode('|', [$this->categoryId, $this->categoryChangedAt, $this->counterpartyId, $this->direction->value, $this->amount, $this->currency]);
    }

    /** Версия решения для его отмены: та же операция могла быть решена снова с той же статьёй. */
    public function decisionVersion(): string
    {
        return $this->categoryVersion().'|'.$this->decidedAt;
    }

    public function isDecided(): bool
    {
        return null !== $this->verdict;
    }

    /** ИИ назвал ту же статью. */
    public function aiAgrees(): bool
    {
        return null !== $this->aiCategoryId && $this->aiCategoryId === $this->categoryId;
    }

    /**
     * Статьи «в один клик»: от ИИ и обычная у контрагента, кроме текущей и недоступных.
     *
     * @param array<string, true> $selectable ID статей, которые можно выбрать
     *
     * @return list<CashCategoryReviewSuggestion>
     */
    public function suggestions(array $selectable): array
    {
        $suggestions = [];
        foreach (array_unique(array_filter([$this->aiCategoryId, $this->usualCategoryId])) as $id) {
            if ($this->multiSplit || $id === $this->categoryId || !isset($selectable[$id])) {
                continue;
            }
            $fromAi = $id === $this->aiCategoryId;
            $suggestions[] = new CashCategoryReviewSuggestion(
                $id,
                (string) ($fromAi ? $this->aiCategoryName : $this->usualCategoryName),
                $fromAi,
                $id === $this->usualCategoryId,
                $fromAi ? $this->aiConfidencePercent : null,
            );
        }

        return $suggestions;
    }

    public function isSelfCheckFor(string $userId): bool
    {
        return $userId === $this->categoryActorUserId;
    }
}

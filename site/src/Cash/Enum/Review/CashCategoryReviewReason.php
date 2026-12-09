<?php

declare(strict_types=1);

namespace App\Cash\Enum\Review;

/**
 * Почему операция попала в очередь проверки статей ДДС (docs/tasks/cash-category-review/plan.md §2).
 */
enum CashCategoryReviewReason: string
{
    case UNCATEGORIZED = 'uncategorized';
    case CATCH_ALL = 'catch_all';
    case DIRECTION_MISMATCH = 'direction_mismatch';
    case COUNTERPARTY_ATYPICAL = 'counterparty_atypical';
    case NEW_COUNTERPARTY = 'new_counterparty';
    case MATERIAL = 'material';
    case AI_DISAGREEMENT = 'ai_disagreement';
    case CHANGED_AFTER_REVIEW = 'changed_after_review';

    public function label(): string
    {
        return match ($this) {
            self::UNCATEGORIZED => 'Без статьи',
            self::CATCH_ALL => 'Статья «Прочие»',
            self::DIRECTION_MISMATCH => 'Статья другого направления',
            self::COUNTERPARTY_ATYPICAL => 'Нетипично для контрагента',
            self::NEW_COUNTERPARTY => 'Новый контрагент',
            self::MATERIAL => 'Существенная сумма',
            self::AI_DISAGREEMENT => 'ИИ предлагает другую',
            self::CHANGED_AFTER_REVIEW => 'Изменена после проверки',
        };
    }
}

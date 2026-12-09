<?php

declare(strict_types=1);

namespace App\Cash\Enum\Review;

/**
 * Кто поставил текущую статью операции. Выводится из разбивки, истории AuditLog и ИИ-подсказки.
 */
enum CashCategorySource: string
{
    case MANUAL = 'manual';
    case RULE = 'rule';
    case AI_AUTO = 'ai_auto';
    case AI_ACCEPTED = 'ai_accepted';
    case IMPORT = 'import';
    case NONE = 'none';

    public function label(): string
    {
        return match ($this) {
            self::MANUAL => 'Вручную',
            self::RULE => 'Автоправило',
            self::AI_AUTO => 'ИИ автоматически',
            self::AI_ACCEPTED => 'ИИ, принято',
            self::IMPORT => 'Импорт',
            self::NONE => 'Нет статьи',
        };
    }
}

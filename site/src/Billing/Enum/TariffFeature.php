<?php

declare(strict_types=1);

namespace App\Billing\Enum;

/**
 * Функция, которую администратор включает в тариф (`billing_tariffs.features`).
 * По умолчанию не входит ни в один тариф. Значение хранится в БД — не переименовывать.
 */
enum TariffFeature: string
{
    case CASH_CATEGORY_AI_CHECK = 'cash_category_ai_check';

    public function label(): string
    {
        return match ($this) {
            self::CASH_CATEGORY_AI_CHECK => 'ИИ-перепроверка статей ДДС',
        };
    }

    public function hint(): string
    {
        return match ($this) {
            self::CASH_CATEGORY_AI_CHECK => 'Кнопка в месячной проверке статей ДДС: ИИ заново определяет статьи и показывает расхождения. Нужен подключённый ИИ; расход — в лимит ИИ кабинета.',
        };
    }
}

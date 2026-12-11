<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

/**
 * ИИ-перепроверка месяца: сколько операций проверено, по скольким ИИ не согласен, сколько ждут ответа.
 */
final readonly class CashCategoryAiCheckStats
{
    public function __construct(public int $checked, public int $disagreed, public int $waiting)
    {
    }
}

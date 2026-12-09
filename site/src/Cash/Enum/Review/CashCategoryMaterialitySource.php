<?php

declare(strict_types=1);

namespace App\Cash\Enum\Review;

/**
 * Откуда порог существенности: задан вручную, рассчитан от оборота или его нет (топ по сумме).
 */
enum CashCategoryMaterialitySource: string
{
    case MANUAL = 'manual';
    case AUTO = 'auto';
    case TOP = 'top';
}

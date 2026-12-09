<?php

declare(strict_types=1);

namespace App\Cash\Enum\Review;

/**
 * Очередь проверяется целиком; выборка — случайные операции без причин, по ней считается точность источников.
 */
enum CashCategoryReviewItemKind: string
{
    case QUEUE = 'queue';
    case SAMPLE = 'sample';
}

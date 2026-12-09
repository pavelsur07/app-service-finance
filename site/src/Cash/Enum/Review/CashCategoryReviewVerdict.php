<?php

declare(strict_types=1);

namespace App\Cash\Enum\Review;

enum CashCategoryReviewVerdict: string
{
    case CONFIRMED = 'confirmed';
    case CORRECTED = 'corrected';
}

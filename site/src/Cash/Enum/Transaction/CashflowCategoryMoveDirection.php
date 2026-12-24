<?php

declare(strict_types=1);

namespace App\Cash\Enum\Transaction;

enum CashflowCategoryMoveDirection: string
{
    case UP = 'up';
    case DOWN = 'down';
}

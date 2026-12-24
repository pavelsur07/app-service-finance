<?php

declare(strict_types=1);

namespace App\Finance\Enum;

enum PLCategoryMoveDirection: string
{
    case UP = 'up';
    case DOWN = 'down';
}

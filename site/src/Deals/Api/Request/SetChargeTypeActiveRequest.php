<?php

declare(strict_types=1);

namespace App\Deals\Api\Request;

/** Нужное состояние, а не переключение: повтор запроса ничего не меняет. */
final readonly class SetChargeTypeActiveRequest
{
    public function __construct(public bool $active)
    {
    }
}

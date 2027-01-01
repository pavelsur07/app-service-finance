<?php

declare(strict_types=1);

namespace App\Finance\Application\DTO;

/** Строка начисления: `effect` — изменение прибыли в рублях со знаком, как в регистре ОПиУ. */
final readonly class AccrualLine
{
    public function __construct(
        public string $categoryId,
        public ?string $categoryCode,
        public string $categoryName,
        public string $effect,
        /** Статья входит в чистую прибыль или её распределение; справочные строки — нет. */
        public bool $inProfit,
        public bool $costOfGoods,
    ) {
    }
}

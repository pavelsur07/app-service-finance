<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

use App\Cash\Enum\Review\CashCategoryMaterialitySource;

/**
 * Порог существенности проверки статей ДДС: сумма в рублях или «топ по сумме», если порога нет.
 */
final readonly class CashCategoryMateriality
{
    public const TOP_SIZE = 10;

    public function __construct(
        public ?string $threshold,
        public CashCategoryMaterialitySource $source,
        /** Рассчитанный от оборота порог — показать рядом с ручным. */
        public ?string $autoThreshold,
    ) {
    }
}

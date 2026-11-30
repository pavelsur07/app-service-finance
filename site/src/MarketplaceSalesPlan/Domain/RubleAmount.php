<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Domain;

use App\Shared\Domain\ValueObject\Money;

/**
 * Цена за единицу, введённая человеком: рубли с копейками, разделитель — точка или запятая, пробелы
 * разрядов допустимы. От 0 до {@see SalesPlanCell::MAX_UNIT_PRICE_MINOR}, не больше двух знаков после
 * разделителя.
 */
final class RubleAmount
{
    /**
     * @return int|null копейки; `null` — не цена (пусто, текст, лишние знаки, вне предела)
     */
    public static function parse(string $value): ?int
    {
        $normalized = str_replace(["\u{00A0}", "\u{202F}", ' ', ','], ['', '', '', '.'], trim($value));
        if (1 !== preg_match('/^\d{1,9}(\.\d{1,2})?$/', $normalized)) {
            return null;
        }
        $minor = Money::fromString($normalized, 'RUB')->amountMinor();

        return $minor <= SalesPlanCell::MAX_UNIT_PRICE_MINOR ? $minor : null;
    }
}

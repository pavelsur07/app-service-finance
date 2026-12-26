<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Application\Service;

use App\MarketplaceEconomics\Infrastructure\Query\SelfBuyoutStore;
use App\MarketplaceOperations\Application\DTO\CheapSale;
use App\MarketplaceOperations\Facade\MarketplaceOperationsFacadeInterface;

/**
 * Подсказки «похоже на самовыкуп»: неотмеченные продажи много дешевле обычной цены товара. Отмечает человек —
 * подсказка ничего не меняет в расчёте. Выкупы с небольшой скидкой (обычное дело на WB) так не найти.
 */
final readonly class SelfBuyoutHints
{
    private const BELOW_PERCENT = 20;
    private const HISTORY_DAYS = 60;
    private const MIN_SALES = 3;

    public function __construct(
        private MarketplaceOperationsFacadeInterface $operations,
        private SelfBuyoutStore $selfBuyouts,
    ) {
    }

    /** @return list<CheapSale> свежие первыми */
    public function forPeriod(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $sales = $this->operations->cheapSales($companyId, $from, $to, self::HISTORY_DAYS, self::BELOW_PERCENT, self::MIN_SALES);
        if ([] === $sales) {
            return [];
        }
        $marked = $this->selfBuyouts->markedPrices($companyId, $from, $to);

        return array_values(array_filter($sales, static function (CheapSale $sale) use ($marked): bool {
            $prices = $marked[$sale->listingId.'|'.$sale->date] ?? [];

            // отметка без цены уже относится ко всем продажам дня: её цену уточняют в списке
            return !\in_array(null, $prices, true) && !\in_array($sale->priceMinor, $prices, true);
        }));
    }
}

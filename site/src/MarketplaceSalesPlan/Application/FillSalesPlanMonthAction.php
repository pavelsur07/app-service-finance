<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Application;

use App\Marketplace\Facade\MarketplaceFacade;
use App\MarketplaceSalesPlan\Application\DTO\FillSalesPlanMonthCommand;
use App\MarketplaceSalesPlan\Application\Service\SalesPlanWriter;
use App\MarketplaceSalesPlan\Domain\MonthSpread;
use App\MarketplaceSalesPlan\Domain\SalesPlanCell;
use App\MarketplaceSalesPlan\Exception\InvalidSalesPlanException;
use App\Shared\Domain\ValueObject\Money;
use Doctrine\DBAL\Connection;
use Webmozart\Assert\Assert;

/**
 * Заполняет месяц плана выбранных листингов: продажи месяца раскладываются по дням
 * ({@see MonthSpread}), каждый день месяца перезаписывается, день с нулём удаляется. Повтор того же
 * заполнения даёт те же строки. Листинг не своей компании или не Ozon/WB отклоняет всю пачку.
 *
 * Точка входа, коммитит сама: транзакция соединения, первым — блокировка плана компании.
 */
final class FillSalesPlanMonthAction
{
    public const int MAX_LISTINGS = 2000;

    public function __construct(
        private readonly Connection $connection,
        private readonly SalesPlanWriter $writer,
        private readonly MarketplaceFacade $marketplace,
    ) {
    }

    /**
     * @return int число записанных и удалённых ячеек
     */
    public function __invoke(FillSalesPlanMonthCommand $command): int
    {
        Assert::uuid($command->companyId);
        Assert::regex($command->month, '/^\d{4}-(0[1-9]|1[0-2])$/', 'Месяц — в виде ГГГГ-ММ.');
        if ([] === $command->listingIds || \count($command->listingIds) > self::MAX_LISTINGS) {
            throw new InvalidSalesPlanException(sprintf('Выберите от 1 до %d листингов.', self::MAX_LISTINGS));
        }
        foreach ($command->listingIds as $listingId) {
            if (1 !== preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $listingId)) {
                throw new InvalidSalesPlanException('Листинг не найден в компании или не на Ozon/WB. План не записан.');
            }
        }
        if ($command->salesQty < 0 || $command->salesQty > SalesPlanCell::MAX_QTY) {
            throw new InvalidSalesPlanException('Продажи за месяц — целое число от 0.');
        }
        foreach (['Средний чек' => $command->checkMinor, 'Себестоимость единицы' => $command->unitCostMinor ?? 0] as $label => $minor) {
            if ($minor < 0 || $minor > SalesPlanCell::MAX_UNIT_PRICE_MINOR) {
                throw new InvalidSalesPlanException(sprintf('%s — от 0 до 10 млн ₽.', $label));
            }
        }
        $first = new \DateTimeImmutable($command->month.'-01');
        $days = MonthSpread::spread($command->salesQty, (int) $first->format('t'));
        $listingIds = array_values(array_unique(array_map(strtolower(...), $command->listingIds)));

        return $this->connection->transactional(function () use ($command, $first, $days, $listingIds): int {
            $this->writer->lock($command->companyId);
            $listings = $this->writer->listings($command->companyId, $listingIds);
            $missing = \count(array_diff($listingIds, array_keys($listings)));
            if ($missing > 0) {
                throw new InvalidSalesPlanException(sprintf('Листинг не найден в компании или не на Ozon/WB: %d шт. План не записан.', $missing));
            }

            $costs = null === $command->unitCostMinor
                ? $this->marketplace->getCostPricesForListingsOnDate($command->companyId, $listingIds, $first)
                : [];
            $cells = [];
            foreach ($listingIds as $listingId) {
                $unitCost = $command->unitCostMinor
                    ?? (isset($costs[$listingId]) ? Money::fromString($costs[$listingId], 'RUB')->amountMinor() : 0);
                foreach ($days as $index => $qty) {
                    $cells[] = SalesPlanCell::fromUnitPrices($listingId, $first->modify(sprintf('+%d days', $index))->format('Y-m-d'), $qty, $command->checkMinor, $unitCost);
                }
            }

            return $this->writer->write($command->companyId, $cells, array_map(static fn (array $listing): string => $listing['channel'], $listings));
        });
    }
}

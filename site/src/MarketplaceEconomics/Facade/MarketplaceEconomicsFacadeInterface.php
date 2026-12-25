<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Facade;

use App\MarketplaceEconomics\Application\DTO\DirectSelfBuyout;
use App\MarketplaceEconomics\Application\DTO\EconomicsCostPrice;
use App\MarketplaceEconomics\Application\DTO\EconomicsDaySum;

/** Витрина экономики SKU для других модулей: только чтение. */
interface MarketplaceEconomicsFacadeInterface
{
    /** @return list<EconomicsDaySum> дни витрины компании в окне дат */
    public function daySums(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to): array;

    /** Себестоимость компании за период: нетто и отдельно возвращённого; `$channel` — только один канал. */
    public function costPrice(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, ?string $channel = null): EconomicsCostPrice;

    /**
     * @param array<string, int> $vatRates
     *
     * @return array<string, array<string, DirectSelfBuyout>> listingId => дата => прямой перенос без разнесения общих расходов
     */
    public function directSelfBuyouts(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, ?string $channel, array $vatRates): array;
}

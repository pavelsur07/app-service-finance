<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Exception;

/**
 * Листинга нет в плане компании: чужой, неизвестный, не Ozon/WB или архивный без плана на месяц.
 */
final class SalesPlanListingNotFoundException extends \DomainException
{
    public function __construct()
    {
        parent::__construct('Товар не найден в плане компании.');
    }
}

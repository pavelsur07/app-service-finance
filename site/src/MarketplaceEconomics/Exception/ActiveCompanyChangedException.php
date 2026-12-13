<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Exception;

/** Страница открыта для одной компании, а активной в сессии стала другая (смена в другой вкладке). */
final class ActiveCompanyChangedException extends \DomainException
{
    public function __construct()
    {
        parent::__construct('Активная компания изменилась. Обновите страницу.');
    }
}

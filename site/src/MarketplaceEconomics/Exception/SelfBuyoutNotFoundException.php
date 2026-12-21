<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Exception;

final class SelfBuyoutNotFoundException extends \DomainException
{
    public function __construct()
    {
        parent::__construct('Отметка самовыкупа не найдена.');
    }
}

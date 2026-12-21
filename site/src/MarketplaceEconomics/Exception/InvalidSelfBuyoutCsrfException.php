<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Exception;

/** Изменяющий запрос отметок самовыкупа без верного `X-CSRF-Token`. */
final class InvalidSelfBuyoutCsrfException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Сессия устарела — обновите страницу.');
    }
}

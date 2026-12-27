<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Exception;

/**
 * Активную компанию сменили после открытия страницы: запрос относился бы к другой компании. Текст — для пользователя.
 */
final class ActiveCompanyChangedException extends \DomainException
{
    public function __construct()
    {
        parent::__construct('Активная компания изменилась. Обновите страницу.');
    }
}

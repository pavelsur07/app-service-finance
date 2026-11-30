<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Exception;

/**
 * План не записан: ввод не прошёл проверку. Сообщение показывается пользователю как есть.
 */
final class InvalidSalesPlanException extends \DomainException
{
}

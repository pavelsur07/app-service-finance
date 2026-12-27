<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Exception;

/**
 * План листинга изменили, пока его правили на экране: ничего не записано. Сообщение показывается пользователю как есть.
 */
final class SalesPlanConflictException extends \DomainException
{
}

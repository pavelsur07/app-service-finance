<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Exception;

/** Отметки самовыкупа не записаны: листинг не компании, дата в будущем, дубль в пакете. Текст — пользователю. */
final class InvalidSelfBuyoutException extends \DomainException
{
}

<?php

declare(strict_types=1);

namespace App\Company\Exception;

/** Контрагент с этим ключом повтора записан с другими данными. */
final class CounterpartyAlreadySavedException extends \DomainException
{
    public static function named(string $name): self
    {
        return new self(sprintf('Контрагент «%s» уже создан из этой формы. Откройте его в списке, чтобы изменить.', $name));
    }
}

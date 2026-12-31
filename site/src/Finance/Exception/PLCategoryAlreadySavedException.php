<?php

declare(strict_types=1);

namespace App\Finance\Exception;

/** Статья с этим ключом повтора уже записана, а повтор пришёл с другими данными — 409. */
final class PLCategoryAlreadySavedException extends \DomainException
{
    public static function named(string $name): self
    {
        return new self(sprintf('Статья уже записана с другими данными: «%s». Последние правки не сохранены.', $name));
    }
}

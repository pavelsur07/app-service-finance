<?php

declare(strict_types=1);

namespace App\Cash\Exception;

/** Статья с этим ключом повтора уже записана, а повтор пришёл с другими данными. */
final class CashflowCategoryAlreadySavedException extends \RuntimeException implements CashApiExceptionInterface
{
    public static function named(string $name): self
    {
        return new self(sprintf('Статья уже записана с другими данными: «%s». Последние правки не сохранены.', $name));
    }

    public function httpStatus(): int
    {
        return 409;
    }

    public function errorCode(): string
    {
        return 'cashflow_category_already_saved';
    }

    public function publicMessage(): string
    {
        return $this->getMessage();
    }
}

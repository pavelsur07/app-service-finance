<?php

declare(strict_types=1);

namespace App\Cash\Exception;

final class CashCategorySuggestionNotFoundException extends \RuntimeException implements CashApiExceptionInterface
{
    public function httpStatus(): int
    {
        return 404;
    }

    public function errorCode(): string
    {
        return 'cash_category_suggestion_not_found';
    }

    public function publicMessage(): string
    {
        return $this->getMessage();
    }

    public static function forId(string $id): self
    {
        return new self(sprintf('Подсказка %s не найдена.', $id));
    }
}

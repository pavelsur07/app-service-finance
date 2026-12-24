<?php

declare(strict_types=1);

namespace App\Cash\Exception;

use App\Cash\Application\DTO\CashflowCategoryUsage;

final class CashflowCategoryInUseException extends \RuntimeException implements CashApiExceptionInterface
{
    public const ADVICE = 'Перенесите операции, платежи и правила на другую статью, затем удалите эту.';

    public static function withUsage(CashflowCategoryUsage $usage): self
    {
        return new self('Статью нельзя удалить. '.$usage->summary().' '.self::ADVICE);
    }

    public static function referenced(\Throwable $previous): self
    {
        return new self('Статью нельзя удалить: на неё ссылаются другие записи. Обновите страницу, чтобы увидеть причину.', 0, $previous);
    }

    public function httpStatus(): int
    {
        return 422;
    }

    public function errorCode(): string
    {
        return 'cashflow_category_in_use';
    }

    public function publicMessage(): string
    {
        return $this->getMessage();
    }
}

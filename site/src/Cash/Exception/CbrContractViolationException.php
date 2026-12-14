<?php

declare(strict_types=1);

namespace App\Cash\Exception;

/**
 * Ответ ЦБ РФ — XML, но не таблица курсов по контракту: сам не пройдёт, нужен человек.
 * Тело ответа в сообщение не попадает.
 */
final class CbrContractViolationException extends \RuntimeException
{
    public static function at(string $element): self
    {
        return new self(sprintf('CBR rates answer is not readable at <%s>', $element));
    }
}

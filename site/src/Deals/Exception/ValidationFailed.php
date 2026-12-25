<?php

declare(strict_types=1);

namespace App\Deals\Exception;

final class ValidationFailed extends \RuntimeException
{
    /**
     * @param array<string, mixed> $errors
     */
    public function __construct(
        string $message = 'Проверьте введённые данные.',
        public readonly array $errors = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}

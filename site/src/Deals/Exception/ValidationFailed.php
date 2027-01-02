<?php

declare(strict_types=1);

namespace App\Deals\Exception;

final class ValidationFailed extends \RuntimeException
{
    public static function projectGroup(): self
    {
        $message = 'Выберите конкретный проект. Для общих сумм есть проект „Общий“';

        return new self($message, ['projectId' => $message]);
    }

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

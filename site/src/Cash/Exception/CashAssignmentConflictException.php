<?php

declare(strict_types=1);

namespace App\Cash\Exception;

/** Пакет назначения не применён и не отменён целиком: данные уже не те, что видел пользователь. */
final class CashAssignmentConflictException extends \DomainException implements CashApiExceptionInterface
{
    /** @param array<string, string> $fields ID операции → причина */
    public function __construct(string $message, private readonly array $fields = [])
    {
        parent::__construct($message);
    }

    /** @return array<string, string> */
    public function fields(): array
    {
        return $this->fields;
    }

    public function httpStatus(): int
    {
        return 409;
    }

    public function errorCode(): string
    {
        return 'cash_assignment_conflict';
    }

    public function publicMessage(): string
    {
        return $this->getMessage();
    }
}

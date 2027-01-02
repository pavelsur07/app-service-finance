<?php

declare(strict_types=1);

namespace App\Cash\Exception;

final class MoneyAccountInputException extends \DomainException implements CashApiExceptionInterface
{
    /** @param array<string,string> $fields */
    public function __construct(string $message, private readonly string $reason = 'validation_failed', private readonly array $fields = [])
    {
        parent::__construct($message);
    }

    /** @return array<string,string> */
    public function fields(): array
    {
        return $this->fields;
    }

    public function httpStatus(): int
    {
        return 'not_found' === $this->reason ? 404 : 422;
    }

    public function errorCode(): string
    {
        return $this->reason;
    }

    public function publicMessage(): string
    {
        return $this->getMessage();
    }
}

<?php

declare(strict_types=1);

namespace App\Balance\Exception;

/** Отказ, привязанный к полям формы. */
final class BalanceFieldsException extends BalanceLedgerException
{
    /** @param non-empty-array<string, string> $fields */
    public function __construct(public readonly array $fields)
    {
        parent::__construct('Проверьте поля формы.');
    }
}

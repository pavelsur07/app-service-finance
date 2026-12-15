<?php

declare(strict_types=1);

namespace App\Cash\Enum\Transaction;

enum CashTransactionAutoRuleConditionOperator: string
{
    case EQUAL = 'EQUAL';
    case GREATER_THAN = 'GREATER_THAN';
    case LESS_THAN = 'LESS_THAN';
    case BETWEEN = 'BETWEEN';
    case NOT_CONTAINS = 'NOT_CONTAINS';
    case CONTAINS = 'CONTAINS';

    case ANY_PHRASE = 'ANY_PHRASE';
    case ALL_WORDS = 'ALL_WORDS';
    case NONE_PHRASES = 'NONE_PHRASES';
    case STARTS_WITH = 'STARTS_WITH';
    case ENDS_WITH = 'ENDS_WITH';
    case EMPTY = 'EMPTY';
    case NOT_EMPTY = 'NOT_EMPTY';

    public function isValueless(): bool
    {
        return self::EMPTY === $this || self::NOT_EMPTY === $this;
    }

    public function isNegativeText(): bool
    {
        return self::NOT_CONTAINS === $this || self::NONE_PHRASES === $this;
    }

    /** Оператор в тексте условия; у BETWEEN значения выводятся через «от … до …». */
    public function label(): string
    {
        return match ($this) {
            self::EQUAL => '=',
            self::GREATER_THAN => '>',
            self::LESS_THAN => '<',
            self::BETWEEN => 'от',
            self::NOT_CONTAINS => 'не содержит',
            self::CONTAINS => 'содержит',
            self::ANY_PHRASE => 'содержит любую фразу',
            self::ALL_WORDS => 'содержит все слова',
            self::NONE_PHRASES => 'не содержит ни одной фразы',
            self::STARTS_WITH => 'начинается с',
            self::ENDS_WITH => 'заканчивается на',
            self::EMPTY => 'пусто',
            self::NOT_EMPTY => 'заполнено',
        };
    }
}

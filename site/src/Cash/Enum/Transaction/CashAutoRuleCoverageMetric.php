<?php

declare(strict_types=1);

namespace App\Cash\Enum\Transaction;

enum CashAutoRuleCoverageMetric: string
{
    case ELIGIBLE = 'eligible';
    case COVERED = 'covered';
    case UNATTRIBUTED = 'unattributed';
    case OBSERVED = 'observed';
    case NO_MATCH = 'no_match';
    case CATEGORY_CONFLICT = 'category_conflict';

    public function label(): string
    {
        return match ($this) {
            self::ELIGIBLE => 'Допустимые для категоризации операции',
            self::COVERED => 'Операции с текущей статьёй от автоправила',
            self::UNATTRIBUTED => 'Операции без однозначного источника статьи',
            self::OBSERVED => 'Операции в наблюдении',
            self::NO_MATCH => 'Операции без подходящего правила статьи',
            self::CATEGORY_CONFLICT => 'Операции с конфликтом статьи',
        };
    }
}

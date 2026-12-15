<?php

declare(strict_types=1);

namespace App\Cash\Domain\Policy;

use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator as Operator;

final class CashAutoRuleText
{
    public static function normalize(?string $value): string
    {
        $text = str_replace('ё', 'е', mb_strtolower((string) $value, 'UTF-8'));
        // Символы внутри номеров и идентификаторов с цифрами остаются значимыми.
        $text = preg_replace('/(?:(?<=\pN)[.,:](?=\pN)|(?<=\pN)[\/\-_](?=[\pL\pN])|(?<=\pL)[\/\-_](?=\pN))(*SKIP)(*F)|[\pP\pZ\s]/u', ' ', $text) ?? '';

        return trim(preg_replace('/ +/', ' ', $text) ?? '');
    }

    /** @return list<string> */
    public static function operands(Operator $operator, ?string $value): array
    {
        $parts = match ($operator) {
            Operator::ANY_PHRASE, Operator::NONE_PHRASES => preg_split('/\R/u', (string) $value) ?: [],
            Operator::ALL_WORDS => explode(' ', self::normalize($value)),
            default => [(string) $value],
        };

        $operands = array_values(array_unique(array_filter(array_map(self::normalize(...), $parts), static fn (string $part): bool => '' !== $part)));
        sort($operands, \SORT_STRING);

        return $operands;
    }

    public static function matches(?string $text, Operator $operator, ?string $value, bool $ignoreNegative = false): bool
    {
        return self::matchesNormalizedText(self::normalize($text), $operator, $value, $ignoreNegative);
    }

    public static function matchesNormalizedText(string $text, Operator $operator, ?string $value, bool $ignoreNegative = false): bool
    {
        if ($operator->isValueless()) {
            return Operator::EMPTY === $operator ? '' === $text : '' !== $text;
        }

        $operands = self::operands($operator, $value);
        if ('' === $text || [] === $operands) {
            return false;
        }
        $first = $operands[0];

        return match ($operator) {
            Operator::EQUAL => $text === $first,
            Operator::CONTAINS => str_contains($text, $first),
            Operator::NOT_CONTAINS => $ignoreNegative || !str_contains($text, $first),
            Operator::STARTS_WITH => str_starts_with($text, $first),
            Operator::ENDS_WITH => str_ends_with($text, $first),
            Operator::ANY_PHRASE => array_any($operands, static fn (string $term): bool => self::containsTerm($text, $term)),
            Operator::ALL_WORDS => array_all($operands, static fn (string $word): bool => self::containsTerm($text, $word)),
            Operator::NONE_PHRASES => $ignoreNegative || !array_any($operands, static fn (string $term): bool => self::containsTerm($text, $term)),
            default => false,
        };
    }

    private static function containsTerm(string $text, string $term): bool
    {
        return str_contains(' '.$text.' ', ' '.$term.' ');
    }
}

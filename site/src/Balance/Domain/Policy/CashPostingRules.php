<?php

declare(strict_types=1);

namespace App\Balance\Domain\Policy;

use App\Balance\Exception\BalanceLedgerException;

final class CashPostingRules
{
    /** @return list<string> */
    public static function keys(string $source, bool $inflow, ?string $category, ?string $party): array
    {
        $suffix = ($inflow ? 'in:' : 'out:').$category;
        $keys = ['tx:'.$source.':'.$party.':'.$suffix];
        if (null !== $category) {
            if (null !== $party) {
                $keys[] = 'party:'.$party.':'.$suffix;
            }
            $keys[] = 'category:'.$suffix;
        }

        return $keys;
    }

    /**
     * @param list<string> $keys
     * @param array<string,string> $rules
     */
    public static function resolve(array $keys, array $rules): string
    {
        $key = self::match($keys, $rules);

        return null === $key ? throw new BalanceLedgerException('Выберите счет расчетов для каждой строки.') : $rules[$key];
    }

    /**
     * Правило, которое действует для строки; null — назначения нет.
     *
     * @param list<string> $keys
     * @param array<string,string> $rules
     */
    public static function match(array $keys, array $rules): ?string
    {
        foreach ($keys as $key) {
            if (isset($rules[$key])) {
                return $key;
            }
        }

        return null;
    }

    /** @return 'operation'|'party'|'category' */
    public static function level(string $key): string
    {
        return match (true) {
            str_starts_with($key, 'tx:') => 'operation',
            str_starts_with($key, 'party:') => 'party',
            default => 'category',
        };
    }

    /**
     * Перекрывает ли правило `$key` более общее `$general`: операция и контрагент — статью, операция — контрагента.
     */
    public static function overrides(string $key, string $general): bool
    {
        $parts = explode(':', $key);
        $target = explode(':', $general);
        if (array_slice($parts, -2) !== array_slice($target, -2)) {
            return false;
        }

        return match ($target[0]) {
            'category' => in_array($parts[0], ['tx', 'party'], true),
            'party' => 'tx' === $parts[0] && $parts[2] === $target[1],
            default => false,
        };
    }

    public static function eligible(string $article, bool $asset): bool
    {
        return in_array($article, $asset
            ? ['AR_MARKETPLACES', 'AR_BUYERS', 'ADVANCES_PAID', 'AR_OTHER', 'TAX_RECEIVABLE', 'LONG_INVESTMENTS', 'FIXED_ASSETS']
            : ['AP_SUPPLIERS', 'ADVANCES_RECEIVED', 'TAX_PAYABLE', 'PAYROLL_PAYABLE', 'SHORT_LOANS', 'AP_OTHER', 'LONG_LOANS', 'LONG_OTHER', 'CONTRIBUTED_CAPITAL'], true);
    }
}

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
        foreach ($keys as $key) {
            if (isset($rules[$key])) {
                return $rules[$key];
            }
        }

        throw new BalanceLedgerException('Выберите счет расчетов для каждой строки.');
    }

    public static function eligible(string $article, bool $asset): bool
    {
        return in_array($article, $asset
            ? ['AR_MARKETPLACES', 'AR_BUYERS', 'ADVANCES_PAID', 'AR_OTHER', 'TAX_RECEIVABLE', 'LONG_INVESTMENTS']
            : ['AP_SUPPLIERS', 'ADVANCES_RECEIVED', 'TAX_PAYABLE', 'PAYROLL_PAYABLE', 'SHORT_LOANS', 'AP_OTHER', 'LONG_LOANS', 'LONG_OTHER', 'CONTRIBUTED_CAPITAL'], true);
    }
}

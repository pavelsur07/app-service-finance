<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Cash\Facade\CashFacade;

/**
 * Проход операций ДДС порциями: в памяти — одна порция.
 *
 * @phpstan-import-type BalanceSource from CashFacade
 */
final readonly class CashOperations
{
    private const int BATCH = 500;

    public function __construct(private CashFacade $cash)
    {
    }

    /** @return \Generator<int, BalanceSource> от ранних к поздним */
    public function each(string $companyId, string $from, string $to): \Generator
    {
        $last = null;
        do {
            $batch = $this->cash->balanceSourcesAfter($companyId, $from, $to, $last, self::BATCH);
            foreach ($batch as $source) {
                yield $source;
                $last = $source;
            }
        } while (self::BATCH === count($batch));
    }
}

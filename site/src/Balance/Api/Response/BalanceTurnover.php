<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Остатки и обороты за период, минимальные единицы валюты книги: opening + increase − decrease = closing. */
#[OA\Schema(required: ['opening', 'increase', 'decrease', 'closing'])]
final readonly class BalanceTurnover
{
    public function __construct(public string $opening, public string $increase, public string $decrease, public string $closing)
    {
    }

    /**
     * Сумма счетов. Обороты складываются без взаимного зачёта: перевод внутри группы — и увеличение, и уменьшение.
     *
     * @param list<array<string, mixed>> $accounts строки `LedgerQuery::statement()`
     */
    public static function sum(array $accounts): self
    {
        $total = ['opening' => '0', 'increase' => '0', 'decrease' => '0', 'closing' => '0'];
        foreach ($accounts as $account) {
            foreach ($total as $key => $value) {
                $total[$key] = bcadd($value, (string) $account[$key], 0);
            }
        }

        return new self($total['opening'], $total['increase'], $total['decrease'], $total['closing']);
    }
}

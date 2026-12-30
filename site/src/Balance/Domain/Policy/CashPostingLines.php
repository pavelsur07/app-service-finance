<?php

declare(strict_types=1);

namespace App\Balance\Domain\Policy;

use App\Balance\Application\DTO\BalancePostingAccount;
use App\Balance\Enum\BalanceDirection;
use App\Balance\Exception\BalanceLedgerException;

final class CashPostingLines
{
    /**
     * @param list<array{account: BalancePostingAccount, amount: string}> $parts
     *
     * @return list<array{accountId: string, direction: string, amount: string}>
     */
    public static function calculate(BalancePostingAccount $money, BalanceDirection $direction, string $amount, string $currency, array $parts): array
    {
        if (!$money->isAsset) {
            throw new BalanceLedgerException('Денежный счет должен быть активом.');
        }
        $total = LedgerAmount::minor($amount, $currency);
        $opposite = BalanceDirection::INCREASE === $direction ? BalanceDirection::DECREASE : BalanceDirection::INCREASE;
        $allocated = '0';
        $byAccount = [];
        foreach ($parts as $part) {
            $account = $part['account'];
            if ($money->id === $account->id) {
                throw new BalanceLedgerException('Денежный и корреспондирующий счета должны различаться.');
            }
            $minor = LedgerAmount::minor($part['amount'], $currency);
            $allocated = bcadd($allocated, $minor, 0);
            $counter = $account->isAsset ? $opposite : $direction;
            if (isset($byAccount[$account->id]) && $byAccount[$account->id]['direction'] !== $counter->value) {
                throw new BalanceLedgerException('Сторона счета в строках разбивки различается.');
            }
            $byAccount[$account->id] = [
                'accountId' => $account->id,
                'direction' => $counter->value,
                'amount' => bcadd($byAccount[$account->id]['amount'] ?? '0', $minor, 0),
            ];
        }
        if ($total !== $allocated) {
            throw new BalanceLedgerException('Сумма строк разбивки не совпадает с суммой операции ДДС.');
        }
        $lines = [['accountId' => $money->id, 'direction' => $direction->value, 'amount' => LedgerAmount::decimal($total, $currency)]];
        foreach ($byAccount as $line) {
            $line['amount'] = LedgerAmount::decimal($line['amount'], $currency);
            $lines[] = $line;
        }

        return $lines;
    }
}

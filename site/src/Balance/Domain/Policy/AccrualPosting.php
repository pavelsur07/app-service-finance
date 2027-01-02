<?php

declare(strict_types=1);

namespace App\Balance\Domain\Policy;

use App\Balance\Application\DTO\BalancePostingAccount;
use App\Balance\Enum\BalanceDirection;
use App\Balance\Exception\BalanceLedgerException;
use App\Finance\Application\DTO\AccrualDocument;
use App\Finance\Application\DTO\AccrualLine;

/**
 * Проводка документа ОПиУ: прибыль против счёта расчётов. Документ проводится целиком или остаётся на разборе.
 *
 * Счёт строки: связанная оплата (долг закроется там же, где оплачен) → площадка документа → статья ОПиУ.
 */
final class AccrualPosting
{
    /**
     * @param array<string, string> $rules
     * @param array<string, BalancePostingAccount> $accounts доступные счета расчётов по id
     * @param array<string, string>|null $payment счёт расчётов связанной оплаты => изменение прибыли, которое её закроет; null — оплаты в книге нет, [] — счёт ей не назначен
     *
     * @return list<array{accountId:string,direction:string,amount:string}> пусто — на прибыль документ не влияет
     */
    public static function calculate(AccrualDocument $document, array $rules, array $accounts, BalancePostingAccount $profit, ?array $payment): array
    {
        if (null !== $document->issue) {
            throw new BalanceLedgerException($document->issue);
        }
        if (null !== $document->manual) {
            throw new BalanceLedgerException($document->manual);
        }
        $effects = [];
        $total = '0';
        foreach ($document->lines as $line) {
            if (!self::counts($line)) {
                continue;
            }
            $account = self::account($document, $line, $rules, $payment);
            if (!isset($accounts[$account])) {
                throw new BalanceLedgerException(sprintf('Счёт расчётов статьи «%s» недоступен.', $line->categoryName));
            }
            if ($profit->id === $account) {
                throw new BalanceLedgerException('Счёт расчётов и счёт прибыли должны различаться.');
            }
            $effects[$account] = bcadd($effects[$account] ?? '0', $line->effect, 2);
            $total = bcadd($total, $line->effect, 2);
        }

        if (null !== $payment && count($payment) > 1) {
            foreach ($effects as $account => $effect) {
                if (0 !== bccomp($effect, $payment[$account], 2)) {
                    throw new BalanceLedgerException('Оплата разнесена на разные счета. Суммы документа должны совпасть с частями оплаты.');
                }
            }
        }

        $lines = [];
        foreach ($effects as $account => $effect) {
            self::add($lines, $accounts[$account], $accounts[$account]->isAsset ? $effect : bcmul($effect, '-1', 2));
        }
        self::add($lines, $profit, $total);

        return $lines;
    }

    /** @return list<string> ключи правил строки от точного к общему */
    public static function keys(AccrualDocument $document, AccrualLine $line): array
    {
        $keys = [];
        if (null !== $document->source && $document->source->isMarketplace()) {
            $keys[] = 'accrual:source:'.$document->source->value;
        }
        $keys[] = 'accrual:category:'.$line->categoryId;

        return $keys;
    }

    /** Себестоимость ведут вручную: сумма показывается, но не проводится. */
    public static function excludedCost(AccrualDocument $document): string
    {
        $sum = '0.00';
        foreach ($document->lines as $line) {
            if ($line->inProfit && $line->costOfGoods) {
                $sum = bcadd($sum, $line->effect, 2);
            }
        }

        return $sum;
    }

    /** Сколько документ добавил бы к прибыли; себестоимость не входит. */
    public static function effect(AccrualDocument $document): string
    {
        return array_reduce($document->lines, static fn (string $sum, AccrualLine $line): string => self::counts($line) ? bcadd($sum, $line->effect, 2) : $sum, '0.00');
    }

    public static function counts(AccrualLine $line): bool
    {
        return $line->inProfit && !$line->costOfGoods;
    }

    /**
     * @param array<string, string> $rules
     * @param array<string, string>|null $payment
     */
    private static function account(AccrualDocument $document, AccrualLine $line, array $rules, ?array $payment): string
    {
        $key = CashPostingRules::match(self::keys($document, $line), $rules);
        $rule = null === $key ? null : $rules[$key];
        if (null !== $payment) {
            return match (true) {
                [] === $payment => throw new BalanceLedgerException('Сначала назначьте счёт связанной оплате.'),
                1 === count($payment) => (string) array_key_first($payment),
                null !== $rule && array_key_exists($rule, $payment) => $rule,
                default => throw new BalanceLedgerException('Оплата разнесена на разные счета. Назначьте статье один из них.'),
            };
        }

        return $rule ?? throw new BalanceLedgerException(sprintf('Выберите счёт расчётов для статьи «%s».', $line->categoryName));
    }

    /** @param list<array{accountId:string,direction:string,amount:string}> $lines */
    private static function add(array &$lines, BalancePostingAccount $account, string $change): void
    {
        $sign = bccomp($change, '0', 2);
        if (0 !== $sign) {
            $lines[] = [
                'accountId' => $account->id,
                'direction' => (1 === $sign ? BalanceDirection::INCREASE : BalanceDirection::DECREASE)->value,
                'amount' => ltrim($change, '-'),
            ];
        }
    }
}

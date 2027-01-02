<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Domain\Policy\AccrualPosting;
use App\Balance\Domain\Policy\CashPostingRules;
use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Facade\BalanceFacade;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Cash\Facade\CashFacade;
use App\Finance\Application\DTO\AccrualDocument;

/**
 * Проводки документов ОПиУ по настройкам книги. Без записи.
 *
 * @phpstan-import-type Settings from CashPostingSettings
 * @phpstan-import-type Choices from CashPostingSettings
 */
final readonly class AccrualCalculator
{
    public const string PROFIT_ACCOUNT = 'ACC_RETAINED';

    public function __construct(private CashFacade $cash, private BalanceFacade $balance, private LedgerQuery $query)
    {
    }

    /**
     * @param list<AccrualDocument> $documents
     * @param array<string, mixed> $book
     * @param Settings $settings
     * @param Choices $choices
     *
     * @return array<string, list<array{accountId:string,direction:string,amount:string}>|BalanceLedgerException> id документа => строки или причина разбора
     */
    public function calculate(string $companyId, array $documents, array $book, array $settings, array $choices): array
    {
        $profit = null;
        foreach ($this->balance->getPostingAccounts($companyId) as $account) {
            if (self::PROFIT_ACCOUNT === $account->code && !$account->isAsset) {
                $profit = $account;
            }
        }
        $payments = $this->payments($companyId, $documents, $book, $settings['rules'], $choices);
        $result = [];
        foreach ($documents as $document) {
            try {
                if ('RUB' !== $book['currency']) {
                    throw new BalanceLedgerException('Начисления ОПиУ доступны только для книги в рублях.');
                }
                if (null === $profit) {
                    throw new BalanceLedgerException('Недоступен счёт прибыли с кодом ACC_RETAINED.');
                }
                $result[$document->id] = AccrualPosting::calculate($document, $settings['rules'], $choices['counter'], $profit, $payments[$document->cashTransactionId ?? ''] ?? null);
            } catch (BalanceLedgerException $e) {
                $result[$document->id] = $e;
            }
        }

        return $result;
    }

    /**
     * Счета расчётов связанных оплат: у проведённой — из её проводки (правило могли сменить позже),
     * у ещё не проведённой — по правилам. Оплаты вне книги (до начала учёта, другая валюта) в ответе нет.
     *
     * @param list<AccrualDocument> $documents
     * @param array<string, mixed> $book
     * @param array<string, string> $rules
     * @param Choices $choices
     *
     * @return array<string, array<string, string>> id оплаты => счёт => изменение прибыли, которое закроет оплату
     */
    private function payments(string $companyId, array $documents, array $book, array $rules, array $choices): array
    {
        $ids = array_values(array_unique(array_filter(array_column($documents, 'cashTransactionId'))));
        if ([] === $ids) {
            return [];
        }
        $result = [];
        $posted = $this->query->paymentAccounts($companyId, $ids);
        foreach ($this->cash->balanceSourcesByIds($companyId, (string) $book['start_date'], '9999-12-31', $ids) as $source) {
            if (!CashPostingSettings::needsCounter($source, (string) $book['currency'])) {
                continue;
            }
            if (isset($posted[$source['id']])) {
                $result[$source['id']] = $posted[$source['id']];
                continue;
            }
            $accounts = [];
            foreach (CashPostingSettings::keys($source) as $index => $keys) {
                $key = CashPostingRules::match($keys, $rules);
                if (null === $key || !isset($choices['counter'][$rules[$key]])) {
                    $accounts = [];
                    break;
                }
                $amount = $source['parts'][$index]['amount'];
                $accounts[$rules[$key]] = bcadd($accounts[$rules[$key]] ?? '0', $source['inflow'] ? $amount : bcmul($amount, '-1', 2), 2);
            }
            $result[$source['id']] = $accounts;
        }

        return $result;
    }
}

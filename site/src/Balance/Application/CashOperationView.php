<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Api\Response\BalanceCashLine;
use App\Balance\Api\Response\BalanceCashOperation;
use App\Balance\Api\Response\BalanceCashPart;
use App\Balance\Domain\Policy\CashPostingRules;
use App\Balance\Domain\Policy\LedgerAmount;
use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Cash\Facade\CashFacade;
use App\Company\Facade\CounterpartyFacade;
use Symfony\Component\Intl\Currencies;

/**
 * Одна операция ДДС: состояние, рассчитанная проводка и действующие назначения. Без записи.
 *
 * @phpstan-import-type BalanceSource from CashFacade
 * @phpstan-import-type Choices from CashPostingSettings
 */
final readonly class CashOperationView
{
    public function __construct(
        private LedgerQuery $query,
        private CashPostingSettings $settings,
        private CashPresetCatalog $catalog,
        private CashFacade $cash,
        private CounterpartyFacade $parties,
    ) {
    }

    public function view(string $companyId, string $sourceId): BalanceCashOperation
    {
        return $this->query->snapshot(fn (): BalanceCashOperation => $this->build($companyId, $sourceId));
    }

    private function build(string $companyId, string $sourceId): BalanceCashOperation
    {
        $book = $this->query->book($companyId);
        $source = $this->cash->balanceSources($companyId, '0001-01-01', '9999-12-31', $sourceId)[0] ?? null;
        if (!$book || !$book['start_date'] || !$book['currency'] || null === $source) {
            throw new BalanceLedgerException('Операция ДДС не найдена.', 404);
        }
        $currency = (string) $book['currency'];
        $rules = $this->settings->read($companyId)['rules'];
        $choices = $this->settings->choices($companyId);
        $plan = $this->catalog->build($companyId);
        $state = $this->query->cashStates($companyId, [$sourceId])[$sourceId] ?? null;
        $inPeriod = $source['date'] >= $book['start_date'] && $source['date'] <= CashPostingSettings::today();
        [$status, $lines] = $this->status($source, $currency, $rules, $choices, $state, (string) $book['start_date']);

        $accounts = array_column($this->cash->listMoneyAccounts($companyId, false), 'name', 'id');
        $categories = array_column($this->cash->getCashflowCategoryTree($companyId), 'name', 'id');
        $party = $source['counterpartyId'];
        $keys = CashPostingSettings::keys($source);
        $broken = CashPostingSettings::unassigned($source, $currency, $rules, $choices);
        $parts = [];
        foreach ($source['parts'] as $index => $part) {
            $rule = CashPostingRules::match($keys[$index], $rules);
            $article = 'category:'.($source['inflow'] ? 'in:' : 'out:').$part['categoryId'];
            $parts[] = new BalanceCashPart(
                $part['categoryId'],
                null === $part['categoryId'] ? null : ($categories[$part['categoryId']] ?? 'Недоступная статья'),
                LedgerAmount::signedMinor($part['amount'], $source['currency']),
                null === $rule ? null : $rules[$rule],
                null === $rule ? null : CashPostingRules::level($rule),
                isset($broken[$index]),
                $plan['suggestions'][$article] ?? null,
                $plan['rows'][$article]['options'] ?? [],
                $plan['rows'][$article]['hint'] ?? false,
            );
        }

        return new BalanceCashOperation(
            $source['id'],
            $source['date'],
            $source['inflow'],
            LedgerAmount::signedMinor($source['amount'], $source['currency']),
            $source['currency'],
            Currencies::getFractionDigits($source['currency']),
            $accounts[$source['accountId']] ?? '',
            null === $source['targetId'] ? null : ($accounts[$source['targetId']] ?? ''),
            $party,
            null === $party ? null : ($this->parties->getLabelsByIds($companyId, [$party])[$party] ?? 'Недоступный контрагент'),
            trim((string) ($this->cash->balanceSourceSummaries($companyId, [$sourceId])[$sourceId]->description ?? '')),
            $status,
            $source['transactionId'],
            $source['targetTransactionId'],
            $state['document_id'] ?? null,
            $inPeriod && CashPostingSettings::needsCounter($source, $currency),
            array_map(static fn (array $line): BalanceCashLine => new BalanceCashLine(($choices['money'][$line['accountId']] ?? $choices['counter'][$line['accountId']])->name, $line['direction'], LedgerAmount::signedMinor($line['amount'], $currency)), $lines),
            $parts,
        );
    }

    /**
     * @param BalanceSource $source
     * @param array<string,string> $rules
     * @param Choices $choices
     * @param array<string,mixed>|null $state
     *
     * @return array{string, list<array{accountId:string,direction:string,amount:string}>}
     */
    private function status(array $source, string $currency, array $rules, array $choices, ?array $state, string $start): array
    {
        try {
            $lines = CashPostingSettings::preview($source, $currency, $rules, $choices);
        } catch (BalanceLedgerException $e) {
            return [$e->getMessage(), []];
        }
        if ($source['date'] < $start) {
            return ['Операция до начала учета.', []];
        }
        $status = 'Готово к проведению';
        if (isset($state['document_id'])) {
            $status = $state['fingerprint'] === ProcessCashPostingAction::fingerprint($source['date'], $lines) ? 'Проведено' : 'Требуется замена проводки';
        }

        return [isset($state['due']) && $source['date'] <= CashPostingSettings::today() ? 'Ожидает обработки' : ($state['failure'] ?? ($source['date'] > CashPostingSettings::today() ? 'Ожидает даты операции.' : $status)), $lines];
    }
}

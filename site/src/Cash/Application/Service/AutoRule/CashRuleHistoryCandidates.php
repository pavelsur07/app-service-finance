<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\AutoRule;

use App\Cash\Application\DTO\CashRuleCandidateEvidence;
use App\Cash\Application\DTO\CashRuleHistoryReport;
use App\Cash\Application\DTO\CashRuleLearningOperation;
use App\Cash\Application\DTO\CashTransactionAutoRuleCandidate;
use App\Cash\Domain\Policy\CashAutoRuleText;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField as Field;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator as Operator;
use App\Cash\Infrastructure\Query\CashTransactionAutoRuleCandidateQuery as History;

/**
 * @phpstan-import-type CandidateCondition from CashTransactionAutoRuleCandidate
 *
 * @phpstan-type Signal array{field: Field, value: string, label: string, conditions: list<CandidateCondition>, reason: string, parent: ?string}
 */
final readonly class CashRuleHistoryCandidates
{
    public const CHECKING_DAYS = 30;
    public const HISTORY_LIMIT = 5000;
    private const DISCOVERY_PHRASE_LIMIT = 12;

    public function __construct(private History $history)
    {
    }

    /** @param array<string, true> $dismissed */
    public function report(string $companyId, \DateTimeImmutable $today, array $dismissed = []): CashRuleHistoryReport
    {
        $checkingFrom = $today->modify('-'.(self::CHECKING_DAYS - 1).' days');
        $trainingFrom = $checkingFrom->modify('-'.History::PERIOD_DAYS.' days');
        $operations = $this->history->learningHistory($companyId, $trainingFrom, $today, self::HISTORY_LIMIT + 1);
        if (\count($operations) > self::HISTORY_LIMIT) {
            return new CashRuleHistoryReport([], true);
        }

        $trainingDate = $checkingFrom->format('Y-m-d');
        // Find recurring signals before allocating a group for each one. The second pass
        // checks candidate phrases across the whole purpose in both windows.
        $support = [];
        foreach ($operations as $operation) {
            if ($operation->date >= $trainingDate) {
                break;
            }
            foreach ($this->signals($operation, self::DISCOVERY_PHRASE_LIMIT) as $key => $signal) {
                $support[$key] = ($support[$key] ?? 0) + 1;
            }
        }
        $stableSignals = array_filter($support, static fn (int $count): bool => $count >= History::MIN_SAMPLES);
        unset($support);

        $groups = [];
        foreach ($operations as $operation) {
            $training = $operation->date < $trainingDate;
            foreach ($this->signals($operation) as $key => $signal) {
                if (isset($stableSignals[$key])) {
                    $groups[$key] ??= ['signal' => $signal, 'training' => [], 'checking' => []];
                    $groups[$key][$training ? 'training' : 'checking'][] = $operation;
                }
            }
        }

        $simpler = [];
        $redundant = [];
        foreach ($groups as $key => $group) {
            $parentKey = $group['signal']['parent'];
            if (null !== $parentKey
                && \count($groups[$parentKey]['training']) === \count($group['training'])
                && \count($groups[$parentKey]['checking']) === \count($group['checking'])) {
                $simpler[$parentKey] = true;
                $redundant[$key] = true;
            }
        }

        // A shorter rule that covers the very same operations wins.
        uasort($groups, static fn (array $a, array $b): int => \count($a['signal']['conditions']) <=> \count($b['signal']['conditions']));
        $seen = [];
        $candidates = [];
        foreach ($groups as $key => $group) {
            $samples = $group['training'];
            $counts = \count($samples);
            if (isset($redundant[$key]) || $counts < History::MIN_SAMPLES) {
                continue;
            }
            $first = $samples[0];
            $dates = array_unique(array_column($samples, 'date'));
            if (!$first->categoryAssignable || \count($dates) < History::MIN_DISTINCT_DATES || array_any($samples, static fn (CashRuleLearningOperation $op): bool => $op->categoryId !== $first->categoryId)) {
                continue;
            }

            $signal = $group['signal'];
            $monthly = [] === $signal['conditions'] && Field::COUNTERPARTY === $signal['field'] && self::monthly($dates);
            if ('' === $signal['reason'] && !$monthly && !isset($simpler[$key])) {
                continue;
            }
            $signature = hash('sha256', implode(',', array_column($samples, 'id')).'|'.implode(',', array_column($group['checking'], 'id')));
            if (isset($seen[$signature])) {
                continue;
            }
            $seen[$signature] = true;
            $mistakes = array_filter($group['checking'], static fn (CashRuleLearningOperation $op): bool => $op->categoryId !== $first->categoryId);

            $candidates[] = new CashTransactionAutoRuleCandidate(
                $signal['field'], $signal['value'], $signal['label'], $first->direction, $first->categoryId, $first->category, $counts, \count($dates),
                array_map(static fn (CashRuleLearningOperation $op): array => ['id' => $op->id, 'date' => $op->date], \array_slice(array_reverse($samples), 0, 5)),
                conditions: $signal['conditions'],
                evidence: new CashRuleCandidateEvidence(
                    match (true) {
                        $monthly => 'Ежемесячные платежи контрагенту',
                        isset($simpler[$key]) && Field::COUNTERPARTY === $signal['field'] => 'Совпадения по контрагенту',
                        isset($simpler[$key]) => 'Совпадения по счёту',
                        default => $signal['reason'],
                    },
                    $trainingFrom->format('Y-m-d'), $trainingDate, $today->format('Y-m-d'), \count($group['checking']), \count($mistakes),
                    array_map(static fn (CashRuleLearningOperation $op): array => ['id' => $op->id, 'date' => $op->date, 'category' => $op->category], \array_slice(array_values($mistakes), 0, 5)),
                    array_count_values(array_column($mistakes, 'category')),
                ),
            );
        }
        usort($candidates, static fn (CashTransactionAutoRuleCandidate $a, CashTransactionAutoRuleCandidate $b): int => $b->sampleCount <=> $a->sampleCount ?: $a->key() <=> $b->key());

        $visible = array_values(array_filter($candidates, static fn (CashTransactionAutoRuleCandidate $candidate): bool => !isset($dismissed[$candidate->key()])));

        return new CashRuleHistoryReport(\array_slice($visible, 0, History::MAX_CANDIDATES), truncated: \count($visible) > History::MAX_CANDIDATES);
    }

    /** @return iterable<string, Signal> */
    private function signals(CashRuleLearningOperation $operation, ?int $phraseLimit = null): iterable
    {
        $direction = $operation->direction->value;
        $account = $direction.'/account/'.$operation->account;
        $party = $direction.'/party/'.$operation->party;
        $accountSignal = ['field' => Field::MONEY_ACCOUNT, 'value' => $operation->account, 'label' => $operation->accountName, 'conditions' => [], 'reason' => '', 'parent' => null];
        $partySignal = ['field' => Field::COUNTERPARTY, 'value' => $operation->party, 'label' => $operation->partyName, 'conditions' => [], 'reason' => '', 'parent' => null];
        yield $account => $accountSignal;
        if ('' !== $operation->party) {
            yield $party => $partySignal;
            // Keep the interval inclusive and use the same two decimal places as the matcher.
            $lower = bcmul(bcdiv($operation->amount, '100', 0), '100', 2);
            $upper = bcadd($lower, '99.99', 2);
            if (bccomp($operation->amount, '0', 2) >= 0) {
                yield $party.'/amount/'.$operation->currency.'/'.$lower => array_replace($partySignal, [
                    'conditions' => [
                        ['field' => Field::CURRENCY, 'operator' => Operator::EQUAL, 'value' => $operation->currency],
                        ['field' => Field::AMOUNT, 'operator' => Operator::BETWEEN, 'value' => $lower, 'valueTo' => $upper],
                    ],
                    'reason' => 'Диапазон суммы в одной валюте',
                    'parent' => $party,
                ]);
            }
        }
        $merchant = CashAutoRuleText::normalize($operation->merchant);
        if ('' !== $merchant && mb_strlen($merchant) <= 255) {
            yield $direction.'/merchant/'.$merchant => [
                'field' => Field::MERCHANT_NAME, 'value' => $merchant, 'label' => $operation->merchant,
                'conditions' => [], 'reason' => 'Продавец по карточным операциям', 'parent' => null,
            ];
        }
        foreach ($this->phrases($operation->description, $phraseLimit) as $phrase) {
            $condition = ['field' => Field::DESCRIPTION, 'operator' => Operator::ANY_PHRASE, 'value' => $phrase];
            if ('' !== $operation->party) {
                yield $party.'/phrase/'.$phrase => array_replace($partySignal, ['conditions' => [$condition], 'reason' => 'Фраза в назначении контрагента', 'parent' => $party]);
            }
            if ('' !== $operation->documentType && mb_strlen($operation->documentType) <= 255) {
                yield $account.'/document/'.json_encode([$operation->documentType, $phrase], \JSON_THROW_ON_ERROR) => array_replace($accountSignal, [
                    'conditions' => [['field' => Field::DOCUMENT_TYPE, 'operator' => Operator::EQUAL, 'value' => $operation->documentType], $condition],
                    'reason' => 'Тип документа и фраза на счёте', 'parent' => $account,
                ]);
            }
        }
    }

    /** @return list<string> */
    private function phrases(string $description, ?int $limit): array
    {
        $words = explode(' ', CashAutoRuleText::normalize($description));
        $phrases = [];
        for ($i = 1, $length = \count($words); $i < $length; ++$i) {
            $phrase = $words[$i - 1].' '.$words[$i];
            if (mb_strlen($phrase) <= 60 && 1 === preg_match('/^\p{L}{2,} \p{L}{2,}$/u', $phrase)) {
                $phrases[$phrase] = $phrase;
                if (null !== $limit && \count($phrases) >= $limit) {
                    break;
                }
            }
        }

        return array_values($phrases);
    }

    /** @param array<int, string> $dates */
    private static function monthly(array $dates): bool
    {
        $monthsByDay = [];
        foreach ($dates as $value) {
            $date = new \DateTimeImmutable($value);
            $month = (int) $date->format('Y') * 12 + (int) $date->format('n');
            $day = $date->format('j');
            $monthsByDay[$day][$month] = true;
            if ($day === $date->format('t')) {
                $monthsByDay['end'][$month] = true;
            }
        }
        foreach ($monthsByDay as $months) {
            foreach (array_keys($months) as $month) {
                if (isset($months[$month + 1], $months[$month + 2])) {
                    return true;
                }
            }
        }

        return false;
    }
}

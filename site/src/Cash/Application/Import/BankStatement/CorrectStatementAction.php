<?php

declare(strict_types=1);

namespace App\Cash\Application\Import\BankStatement;

use App\Cash\Application\Service\Accounts\DailyBalanceRecalculator;
use App\Cash\Application\Service\CashSettlementSourceLifecycle;
use App\Cash\Application\Service\PaymentPlan\PaymentPlanMatcher;
use App\Cash\Application\Service\Transaction\CashTransactionService;
use App\Cash\Application\Service\Transaction\CashTransactionSplitSynchronizer;
use App\Cash\Domain\Policy\CardPurchasePayeePolicy;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Domain\Service\CounterpartyNameNormalizer;
use App\Company\Enum\CounterpartyType;
use App\Company\Facade\CounterpartyFacade;
use Doctrine\ORM\EntityManagerInterface;

final readonly class CorrectStatementAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private CashTransactionRepository $repository,
        private CashTransactionService $transactions,
        private CashSettlementSourceLifecycle $lifecycle,
        private CashTransactionSplitSynchronizer $splits,
        private DailyBalanceRecalculator $balances,
        private PaymentPlanMatcher $plans,
        private CounterpartyFacade $parties,
        private CounterpartyNameNormalizer $names,
        private CardPurchasePayeePolicy $cards,
    ) {
    }

    /**
     * @param array<string,array<string,mixed>> $changes по ID заблокированных операций
     *
     * @return array<string,string> причины отказа
     */
    public function __invoke(string $companyId, array $changes): array
    {
        $groups = $ranges = $removed = $edited = $accounts = $parties = [];
        $rejected = array_fill_keys(array_keys($changes), 'ambiguous_source');
        foreach ($changes as $id => $change) {
            $groups[$change['old_account']][] = $id;
        }
        ksort($groups);
        foreach ($groups as $old => $ids) {
            foreach ($this->repository->findForDescriptionUpdate($companyId, $old, $ids) as $tx) {
                $id = (string) $tx->getId();
                $row = $changes[$id];
                if ('onec' !== $tx->getImportSource() || $tx->getExternalId() !== $row['external_id']) {
                    continue;
                }
                $company = $tx->getCompany();
                $date = new \DateTimeImmutable($row['date']);
                $from = min($tx->getOccurredAt(), $date);
                if (null !== $company->getFinanceLockBefore() && $from < $company->getFinanceLockBefore()) {
                    $rejected[$id] = 'closed_period';
                    continue;
                }
                $rejected[$id] = 'linked_transaction';
                if ($tx->isTransfer() || $tx->getSplits()->count() > 1 || !$tx->getDocuments()->isEmpty()) {
                    continue;
                }
                $account = $accounts[$row['account']] ??= $this->transactions->resolveAccount($row['account'], $companyId);
                if ($row['currency'] !== $account->getCurrency()) {
                    $rejected[$id] = 'currency_mismatch';
                    continue;
                }
                try {
                    $this->transactions->assertStandaloneTransaction($tx);
                    $this->lifecycle->changing($tx, true);
                } catch (\DomainException) {
                    continue;
                }
                if (!$row['active']) {
                    $tx->markDeleted(null, 'onec:'.$row['reason']);
                    $removed[] = $tx;
                } else {
                    if ($tx->isDeleted()) {
                        $tx->restore();
                    }
                    $amountChanged = 0 !== bccomp($tx->getAmount(), $row['amount'], 2);
                    $vatChanged = $amountChanged || $tx->getOccurredAt() != $date || $tx->getDirection()->value !== $row['direction'] || $tx->getCurrency() !== $row['currency'];
                    $tx->setMoneyAccount($account)->setAmount($row['amount'])->setCurrency($row['currency'])
                        ->setDirection(CashDirection::from($row['direction']))->setOccurredAt($date);
                    if (array_key_exists('description', $row) && !$tx->isImportedDescriptionOverridden()) {
                        $tx->setDescription($row['description']);
                    }
                    if (array_key_exists('restore_party_id', $row)) {
                        $tx->setCounterparty($this->transactions->resolveCounterparty($row['restore_party_id'], $companyId));
                    } elseif (array_key_exists('party', $row)) {
                        $inn = $row['party']['inn'] ?? '';
                        $name = $row['party']['name'] ?? '';
                        if (null === $row['party']) {
                            $tx->setCounterparty(null);
                        } elseif (preg_match('/^[0-9]{10}$/D', $inn) && '' !== $name && !$this->cards->isBankStandIn($row['description'] ?? null, $name)) {
                            $parties[$inn] ??= $this->parties->findOrCreateByInn($company, $inn, $this->names->normalize($name), CounterpartyType::LEGAL_ENTITY);
                            $tx->setCounterparty($parties[$inn]);
                        } else {
                            $tx->setCounterparty(null);
                        }
                    }
                    if ($vatChanged && (null !== $tx->getVatRatePercent() || null !== $tx->getVatAmount())) {
                        $this->transactions->applyVat($tx, $company, $tx->getDirection(), $row['amount']);
                    }
                    $split = $tx->getSplits()->first();
                    if ($amountChanged && false !== $split) {
                        $this->splits->sync($tx, $split->getSource());
                    }
                    $edited[] = $tx;
                }
                foreach ([$old, $row['account']] as $target) {
                    $ranges[$target] = min($ranges[$target] ?? $from, $from);
                }
                unset($rejected[$id]);
            }
        }
        if ([] !== $ranges && isset($company)) {
            $this->em->flush();
            ksort($ranges);
            foreach ($ranges as $target => $from) {
                $this->balances->recalcRange($company, $from, new \DateTimeImmutable('today'), [$target]);
            }
            if ([] !== $removed) {
                $this->plans->releaseForTransactions($companyId, $removed);
            }
            foreach ($edited as $tx) {
                $this->plans->releaseIfStale($tx);
            }
            $this->em->flush();
        }

        return $rejected;
    }
}

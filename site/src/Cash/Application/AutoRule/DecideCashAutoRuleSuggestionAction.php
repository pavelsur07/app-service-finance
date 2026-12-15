<?php

declare(strict_types=1);

namespace App\Cash\Application\AutoRule;

use App\Cash\Application\Service\AutoRule\CashAutoRuleSuggestions;
use App\Cash\Application\Service\AutoRule\CashMerchantAliases;
use App\Cash\Application\Service\CashSettlementSourceLifecycle;
use App\Cash\Application\Service\Transaction\CashTransactionSplitSynchronizer;
use App\Cash\Domain\Event\CashTransactionsChanged;
use App\Cash\Enum\Transaction\CashCategorySuggestionDecisionOutcome as Outcome;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Cash\Infrastructure\Query\CashAutoRuleSuggestionDecisions;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Webmozart\Assert\Assert;

final readonly class DecideCashAutoRuleSuggestionAction
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private CashflowCategoryRepository $categories,
        private CashTransactionRepository $transactions,
        private CashTransactionAutoRuleRepository $rules,
        private CashAutoRuleSuggestions $suggestions,
        private CashAutoRuleSuggestionDecisions $decisions,
        private CashSettlementSourceLifecycle $settlementLifecycle,
        private CashMerchantAliases $aliases,
        private CashTransactionSplitSynchronizer $splits,
        private ClockInterface $clock,
        private EventDispatcherInterface $events,
    ) {
    }

    public function __invoke(
        string $companyId,
        string $transactionId,
        string $ruleId,
        int $revision,
        string $actorId,
        string $token,
        bool $accept,
    ): Outcome {
        Assert::uuid($companyId);
        Assert::uuid($transactionId);
        Assert::uuid($ruleId);
        Assert::uuid($actorId);
        $requested = $accept ? Outcome::ACCEPTED : Outcome::DISMISSED;

        [$outcome, $changed] = $this->entityManager->wrapInTransaction(function () use ($companyId, $transactionId, $ruleId, $revision, $actorId, $token, $requested): array {
            $this->categories->lockTree($companyId);
            $db = $this->entityManager->getConnection();
            $db->fetchOne('SELECT id FROM companies WHERE id = ? FOR SHARE', [$companyId]);
            $transaction = $this->transactions->findOneByIdAndCompanyIdForUpdate($transactionId, $companyId);
            if (null === $transaction) {
                return [Outcome::STALE, false];
            }
            $decided = $this->decisions->forTransaction($companyId, $transactionId)[$ruleId.':'.$revision] ?? null;
            if (null !== $decided) {
                return [$requested->value === $decided ? $requested : Outcome::STALE, false];
            }

            $this->settlementLifecycle->lockWithComposition($transaction);
            $currentRevision = $db->fetchOne(
                'SELECT revision FROM cash_transaction_auto_rule WHERE company_id = ? AND id = ? FOR SHARE',
                [$companyId, $ruleId],
            );
            if (false === $currentRevision || $revision !== (int) $currentRevision) {
                return [Outcome::STALE, false];
            }
            $rule = $this->rules->findOneByIdAndCompanyId($ruleId, $companyId);
            if (null === $rule || $revision !== $rule->getRevision()) {
                return [Outcome::STALE, false];
            }
            $this->categories->findTreeByCompany($transaction->getCompany(), refresh: true);
            if ($rule->hasCardSignals()) {
                $this->aliases->fingerprint($companyId, refresh: true);
            }
            $suggestion = $this->suggestions->forRule($transaction, $rule, $actorId);
            if (null === $suggestion || !hash_equals($suggestion->token, $token)) {
                return [Outcome::STALE, false];
            }

            $changed = Outcome::ACCEPTED === $requested;
            if ($changed) {
                $transaction->setCashflowCategory($suggestion->category);
                $this->splits->sync($transaction, CashTransactionSplitSource::MANUAL);
            }

            $this->decisions->record($companyId, $transactionId, $ruleId, $revision, (string) $suggestion->category->getId(), $actorId, $requested, $this->clock->now());

            return [$requested, $changed];
        });
        if ($changed) {
            $this->events->dispatch(new CashTransactionsChanged($companyId));
        }

        return $outcome;
    }
}

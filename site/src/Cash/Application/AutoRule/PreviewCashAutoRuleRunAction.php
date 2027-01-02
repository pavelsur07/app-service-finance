<?php

declare(strict_types=1);

namespace App\Cash\Application\AutoRule;

use App\Cash\Application\DTO\CashAutoRuleRunFilter;
use App\Cash\Application\Service\AutoRule\CashAutoRuleApplicationPlanner;
use App\Cash\Application\Service\AutoRule\CashAutoRuleRunPlanner;
use App\Cash\Application\Service\AutoRule\CashTransactionAutoRuleProvenanceResolver;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Infrastructure\Query\CashAutoRuleRunStore;
use App\Cash\Infrastructure\Query\CashCategoryReviewQuery;
use App\Cash\Repository\Accounts\MoneyAccountRepository;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Application\DTO\FinancialResponsibilityCenterProjectDTO;
use App\Company\Entity\Company;
use App\Company\Facade\FinancialResponsibilityCenterFacade;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;

final readonly class PreviewCashAutoRuleRunAction
{
    public function __construct(
        private Connection $db,
        private CashAutoRuleRunStore $runs,
        private CashTransactionRepository $transactions,
        private CashTransactionAutoRuleRepository $rules,
        private CashflowCategoryRepository $categories,
        private MoneyAccountRepository $accounts,
        private CashAutoRuleApplicationPlanner $planner,
        private CashAutoRuleRunPlanner $runPlanner,
        private FinancialResponsibilityCenterFacade $centers,
        private CashTransactionAutoRuleProvenanceResolver $provenance,
        private CashCategoryReviewQuery $reviews,
    ) {
    }

    public function __invoke(Company $company, string $actorId, CashAutoRuleRunFilter $filter): string
    {
        $companyId = (string) $company->getId();
        $runId = Uuid::uuid7()->toString();
        $this->db->transactional(function () use ($company, $actorId, $filter, $companyId, $runId): void {
            if (1 === $this->db->getTransactionNestingLevel()) {
                $this->db->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }

            $rules = array_values($this->rules->findActiveByCompany($company));
            $this->checkFilters($company, $filter, array_map(static fn ($rule): ?string => $rule->getId(), $rules));
            $this->categories->findTreeByCompany($company);
            $pairs = $this->planner->requiresPairSnapshot($rules) ? $this->centers->getActivePairs($companyId, forAllocation: true) : [];
            $this->runs->create($companyId, $runId, $actorId, $filter);
            $batch = [];
            foreach ($this->transactions->iterateForAutoRulePreview($company, $filter->from, $filter->to, $filter->accountIds) as $transaction) {
                $batch[] = $transaction;
                if (100 === count($batch)) {
                    $this->capture($companyId, $runId, $filter, $batch, $rules, $pairs);
                    $batch = [];
                }
            }
            if ([] !== $batch) {
                $this->capture($companyId, $runId, $filter, $batch, $rules, $pairs);
            }
        });

        return $runId;
    }

    /**
     * @param list<CashTransaction> $batch
     * @param list<CashTransactionAutoRule> $rules
     * @param list<FinancialResponsibilityCenterProjectDTO> $pairs
     */
    private function capture(string $companyId, string $runId, CashAutoRuleRunFilter $filter, array $batch, array $rules, array $pairs): void
    {
        $provenance = [];
        $verdicts = [];
        if ($filter->mode->replacesAutoAssigned() && [] !== $rules) {
            $provenance = $this->provenance->resolveBatch($companyId, $batch);
            $assigned = [];
            foreach ($batch as $tx) {
                $categoryId = $tx->getCashflowCategory()?->getId();
                if (null !== $categoryId) {
                    $assigned[(string) $tx->getId()] = $categoryId;
                }
            }
            $verdicts = $this->reviews->currentVerdicts($companyId, $assigned);
        }

        $items = [];
        foreach ($batch as $transaction) {
            $id = (string) $transaction->getId();
            $result = $this->runPlanner->calculate(
                $transaction, $rules, $filter->mode, $pairs, $filter->ruleIds,
                $provenance[$id] ?? null, isset($verdicts[$id]),
            );
            if (null !== $result) {
                $items[] = [
                    'transaction_id' => $id,
                    'occurred_at' => $transaction->getOccurredAt()->format('Y-m-d'),
                    'currency' => $transaction->getCurrency(),
                    'direction' => $transaction->getDirection()->value,
                    'amount' => $transaction->getAmount(),
                    'fingerprint' => $result['fingerprint'],
                    'details' => $result['details'],
                ];
            }
        }
        if ([] !== $items) {
            $this->runs->addItems($companyId, $runId, $items);
        }
    }

    /** @param list<?string> $ruleIds */
    private function checkFilters(Company $company, CashAutoRuleRunFilter $filter, array $ruleIds): void
    {
        if ([] !== array_diff($filter->ruleIds, $ruleIds)) {
            throw new \DomainException('Выберите действующие правила вашей компании.');
        }
        if ([] === $filter->accountIds) {
            return;
        }

        $accounts = $this->accounts->findByFilters($company, null, null, null, null, []);
        if ([] !== array_diff($filter->accountIds, array_map(static fn ($account): ?string => $account->getId(), $accounts))) {
            throw new \DomainException('Выберите счета вашей компании.');
        }
    }
}

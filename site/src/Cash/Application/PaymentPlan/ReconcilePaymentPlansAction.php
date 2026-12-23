<?php

declare(strict_types=1);

namespace App\Cash\Application\PaymentPlan;

use App\Cash\Application\Service\PaymentPlan\PaymentPlanMatcher;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Infrastructure\Query\PaymentPlanReconciliationQuery;
use App\Shared\Entity\AuditLog;
use App\Shared\Enum\AuditLogAction;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

final readonly class ReconcilePaymentPlansAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private PaymentPlanReconciliationQuery $query,
        private PaymentPlanMatcher $matcher,
    ) {
    }

    /** @param list<string> $ids */
    public function automatic(string $companyId, string $from, string $to, array $ids = []): int
    {
        $scope = array_fill_keys($ids, true);
        $decisions = [];
        foreach ($this->query->preview($companyId, $from, $to, true) as $row) {
            if ('exact' === $row->kind && ([] === $scope || isset($scope[$row->plan]) || isset($scope[$row->transaction]))) {
                $decisions[$row->key] = 'auto';
            }
        }

        $count = 0;
        foreach (array_chunk($decisions, 100, true) as $batch) {
            $count += $this->decide($companyId, $from, $to, $batch);
        }

        return $count;
    }

    /** @param array<string,string> $decisions */
    public function decide(string $companyId, string $from, string $to, array $decisions, ?string $actor = null): int
    {
        return $this->em->wrapInTransaction(function () use ($companyId, $from, $to, $decisions, $actor): int {
            $db = $this->em->getConnection();
            $db->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['payment-reconciliation/'.$companyId]);
            $exactOnly = null === $actor && !array_diff($decisions, ['auto']);
            $plans = $facts = [];
            foreach ($this->query->preview($companyId, $from, $to, $exactOnly) as $row) {
                if (isset($decisions[$row->key]) && null !== $row->transaction) {
                    $plans[$row->plan] = true;
                    $facts[$row->transaction] = true;
                }
            }
            if ([] === $plans) {
                return 0;
            }

            // Как при правке операции, сначала блокируем факты, затем планы по UUID.
            $db->executeQuery('SELECT id FROM cash_transaction WHERE company_id=? AND id IN (?) ORDER BY id FOR UPDATE',
                [$companyId, array_keys($facts)], [1 => ArrayParameterType::STRING]);
            $db->executeQuery('SELECT id FROM payment_plan WHERE company_id=? AND id IN (?) ORDER BY id FOR UPDATE',
                [$companyId, array_keys($plans)], [1 => ArrayParameterType::STRING]);
            /** @var array<string, PaymentPlan> $locked */
            $locked = $this->em->createQuery('SELECT p FROM '.PaymentPlan::class.' p INDEX BY p.id WHERE IDENTITY(p.company)=:company AND p.id IN (:ids)')
                ->setParameter('company', $companyId)->setParameter('ids', array_keys($plans))->setHint(Query::HINT_REFRESH, true)->getResult();
            /** @var array<string, CashTransaction> $transactions */
            $transactions = $this->em->createQuery('SELECT t FROM '.CashTransaction::class.' t INDEX BY t.id WHERE IDENTITY(t.company)=:company AND t.id IN (:ids)')
                ->setParameter('company', $companyId)->setParameter('ids', array_keys($facts))->getResult();
            $count = 0;
            $usedPlans = $usedFacts = [];
            $rows = $this->query->preview($companyId, $from, $to, $exactOnly);
            if (null !== $actor) {
                $available = array_column($rows, null, 'key');
                foreach ($decisions as $key => $choice) {
                    if (!isset($available[$key]->transaction) || ('auto' === $choice && 'exact' !== $available[$key]->kind)) {
                        return 0;
                    }
                }
            }
            foreach ($rows as $row) {
                $decision = $decisions[$row->key] ?? null;
                if (null === $row->transaction || !isset($locked[$row->plan], $transactions[$row->transaction])
                    || !\in_array($decision, ['auto', 'confirm', 'reject'], true)
                    || ('auto' === $decision && 'exact' !== $row->kind)) {
                    continue;
                }

                $plan = $locked[$row->plan];
                if ('reject' === $decision) {
                    $plan->rejectTransaction($row->transaction);
                } else {
                    if (isset($usedPlans[$row->plan]) || isset($usedFacts[$row->transaction])) {
                        throw new \DomainException('Выберите одну операцию для каждого плана и один план для каждой операции.');
                    }
                    $usedPlans[$row->plan] = $usedFacts[$row->transaction] = true;
                    $this->matcher->link($plan, $transactions[$row->transaction], 'confirm' === $decision);
                }
                $this->em->persist(new AuditLog($companyId, PaymentPlan::class, $row->plan, AuditLogAction::UPDATE,
                    ['reconciliation' => ['decision' => $decision, 'transaction' => $row->transaction]], $actor));
                ++$count;
            }

            return $count;
        });
    }
}

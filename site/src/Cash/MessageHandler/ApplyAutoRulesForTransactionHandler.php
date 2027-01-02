<?php

declare(strict_types=1);

namespace App\Cash\MessageHandler;

use App\Cash\Application\Service\AutoRule\AutoRuleDispatchGuard;
use App\Cash\Application\Service\AutoRule\CashAutoRuleConflictRecorder;
use App\Cash\Application\Service\AutoRule\CashAutoRuleRunPlanner;
use App\Cash\Application\Service\AutoRule\CashTransactionAutoRuleProvenanceResolver;
use App\Cash\Application\Service\AutoRule\CashTransactionAutoRuleService;
use App\Cash\Application\Service\Category\CashflowSystemCategoryService;
use App\Cash\Application\Service\Transaction\CashTransactionSplitSynchronizer;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleApplyMode;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Cash\Infrastructure\Doctrine\CashAutoRuleCommitBarrier;
use App\Cash\Infrastructure\Query\CashAssignmentBatchStore;
use App\Cash\Infrastructure\Query\CashAutoRuleRunStore;
use App\Cash\Message\ApplyAutoRulesForTransaction;
use App\Cash\Message\ApplyCashAutoRuleRunItem;
use App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Shared\Entity\AuditLog;
use App\Shared\Enum\AuditLogAction;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class ApplyAutoRulesForTransactionHandler
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CashTransactionRepository $transactionRepository,
        private readonly CashTransactionAutoRuleService $autoRuleService,
        private readonly CashTransactionSplitSynchronizer $splitSynchronizer,
        private readonly CashflowSystemCategoryService $cashflowSystemCategoryService,
        private readonly AutoRuleDispatchGuard $dispatchGuard,
        private readonly CashTransactionAutoRuleProvenanceResolver $provenanceResolver,
        private readonly LoggerInterface $logger,
        private readonly CashAutoRuleConflictRecorder $conflictRecorder,
        private readonly CashAutoRuleRunStore $runs,
        private readonly CashAutoRuleRunPlanner $runPlanner,
        private readonly CashTransactionAutoRuleRepository $rules,
        private readonly CashAutoRuleCommitBarrier $commitBarrier,
        private readonly CashAssignmentBatchStore $assignments,
    ) {
    }

    public function __invoke(ApplyAutoRulesForTransaction $message): void
    {
        if (!$this->commitBarrier->canProcess($this->entityManager->getConnection(), $message)) {
            return;
        }

        $correlationId = $message->correlationId ?? Uuid::uuid7()->toString();

        // Блокировка транзакции держится от чтения до flush: параллельное ручное применение правила
        // иначе вставило бы ту же строку разбивки дважды — GlitchTip #414.
        $this->entityManager->wrapInTransaction(function () use ($message, $correlationId): void {
            $this->handle($message, $correlationId);
        });
    }

    private function handle(ApplyAutoRulesForTransaction $message, string $correlationId): void
    {
        $this->entityManager->getConnection()->fetchOne('SELECT id FROM companies WHERE id = ? FOR SHARE', [$message->companyId]);
        $transaction = $this->transactionRepository->findOneByIdAndCompanyIdForUpdate(
            $message->transactionId,
            $message->companyId,
        );

        if (!$transaction instanceof CashTransaction) {
            $this->logger->warning('Cash auto rules: transaction not found', [
                'transactionId' => $message->transactionId,
                'companyId' => $message->companyId,
                'correlationId' => $correlationId,
                'createdAt' => $message->createdAt->format(\DATE_ATOM),
                'mode' => $message->mode->value,
            ]);

            return;
        }

        $this->entityManager->refresh($transaction->getCompany());
        $skipReason = $this->autoRuleService->getSkipReason($transaction)?->value;
        if (null === $skipReason && $this->assignments->isUndoneSince($message->companyId, $message->transactionId, $message->createdAt->format(\DATE_ATOM))) {
            $skipReason = 'assignment_undone';
        }
        if (null !== $skipReason) {
            $this->logger->info('Cash auto rules skipped', [
                'transactionId' => $transaction->getId(),
                'companyId' => $message->companyId,
                'correlationId' => $correlationId,
                'messageCreatedAt' => $message->createdAt->format(\DATE_ATOM),
                'reason' => $skipReason,
                'mode' => $message->mode->value,
            ]);

            $this->entityManager->clear();

            return;
        }

        $match = $this->autoRuleService->match($transaction);
        $this->conflictRecorder->record($transaction, $match);
        $rule = $match->rule;
        $provenance = $message->mode->replacesAutoAssigned() && $match->hasWinners()
            ? $this->provenanceResolver->resolve($transaction)
            : null;
        $applicationPlan = $this->autoRuleService->applyMatch(
            $transaction,
            $match,
            $message->mode,
            $provenance,
        );
        $changed = $applicationPlan?->hasChanges() ?? false;
        $ruleId = null;
        $ruleName = null;

        if ($match->hasConflict()) {
            $this->logger->warning('Cash auto rules: conflict detected', [
                'transactionId' => $transaction->getId(),
                'companyId' => $message->companyId,
                'correlationId' => $correlationId,
                'ruleIds' => array_map(
                    static fn (CashTransactionAutoRule $conflictingRule): string => (string) $conflictingRule->getId(),
                    $match->conflictingRules,
                ),
                'fields' => array_keys($match->conflicts),
                'mode' => $message->mode->value,
            ]);
        }

        if (null !== $rule) {
            $ruleId = $rule->getId();
            $ruleName = $rule->getName();
        }

        $assignedUnallocated = null === $transaction->getCashflowCategory();
        if ($assignedUnallocated) {
            $unallocatedCategory = $this->cashflowSystemCategoryService->getOrCreateUnallocated($transaction->getCompany());
            $transaction->setCashflowCategory($unallocatedCategory);
            $changed = true;
        }

        if (null !== $applicationPlan && $applicationPlan->hasChanges()) {
            $this->entityManager->persist(new AuditLog(
                (string) $transaction->getCompany()->getId(),
                CashTransaction::class,
                (string) $transaction->getId(),
                AuditLogAction::UPDATE,
                $applicationPlan->auditDiff($correlationId, $message->mode),
                $message->initiatedByUserId,
            ));
        }

        if ($changed) {
            $this->dispatchGuard->suppress(
                function () use ($transaction): void {
                    // Строки зеркалят колонку в том же flush: иначе между записью категории
                    // и появлением строки остаётся окно, в котором они расходятся.
                    $this->splitSynchronizer->sync($transaction, CashTransactionSplitSource::AUTO);
                    $this->entityManager->flush();
                },
                $applicationPlan?->hasChanges() ? $applicationPlan : null,
            );
        }

        $this->logger->info('Cash auto rules applied', [
            'transactionId' => $transaction->getId(),
            'companyId' => $message->companyId,
            'correlationId' => $correlationId,
            'messageCreatedAt' => $message->createdAt->format(\DATE_ATOM),
            'changed' => $changed,
            'categoryIssue' => $applicationPlan?->categoryIssue,
            'pairIssue' => $applicationPlan?->pairIssue?->value,
            'assignedUnallocated' => $assignedUnallocated,
            'conflict' => $match->hasConflict(),
            'ruleId' => $ruleId,
            'ruleName' => $ruleName,
            'mode' => $message->mode->value,
            'initiatedByUserId' => $message->initiatedByUserId,
        ]);

        $this->entityManager->clear();
    }

    #[AsMessageHandler]
    public function applyRunItem(ApplyCashAutoRuleRunItem $message): void
    {
        $context = ['companyId' => $message->companyId, 'runId' => $message->runId, 'transactionId' => $message->transactionId];
        $this->logger->info('Cash auto rule run item started', $context);
        $status = $this->entityManager->wrapInTransaction(function () use ($message): ?string {
            $run = $this->runs->find($message->companyId, $message->runId);
            if (null === $run || null === $run['confirmed_at']) {
                return null;
            }
            $this->entityManager->getConnection()->fetchOne('SELECT id FROM companies WHERE id = ? FOR SHARE', [$message->companyId]);
            $fingerprint = $this->runs->lockPendingFingerprint($message->companyId, $message->runId, $message->transactionId);
            if (null === $fingerprint) {
                return null;
            }
            $transaction = $this->transactionRepository->findOneByIdAndCompanyIdForUpdate($message->transactionId, $message->companyId);
            if (null !== $transaction) {
                $this->entityManager->refresh($transaction->getCompany());
            }
            // Статью сняли отменой после подтверждения запуска: он рассчитан на прежнее решение.
            $undone = null !== $transaction && $this->assignments->isUndoneSince($message->companyId, $message->transactionId, $run['confirmed_at']);
            $status = null === $transaction ? 'missing' : ($undone ? 'stale' : $this->handleConfirmed(
                $transaction, $message->runId, $fingerprint,
                CashTransactionAutoRuleApplyMode::from($run['filters']['mode']), $run['filters']['rules'], $run['actor_id'],
            ));
            $this->runs->finishItem($message->companyId, $message->runId, $message->transactionId, $status);
            $this->entityManager->clear();

            return $status;
        });
        $this->logger->info('Cash auto rule run item finished', $context + ['status' => $status]);
    }

    /** @param list<string> $ruleIds */
    private function handleConfirmed(
        CashTransaction $transaction,
        string $runId,
        string $fingerprint,
        CashTransactionAutoRuleApplyMode $mode,
        array $ruleIds,
        string $actorId,
    ): string {
        if (null !== $this->autoRuleService->getSkipReason($transaction)) {
            return 'stale';
        }
        $rules = array_values($this->rules->findActiveByCompany($transaction->getCompany()));
        $result = $this->runPlanner->calculate($transaction, $rules, $mode, ruleIds: $ruleIds);
        $plan = $result['plan'] ?? null;
        $match = $result['match'] ?? null;
        if (null === $plan || null === $match || !$plan->hasChanges() || !hash_equals($fingerprint, $result['fingerprint'] ?? '')) {
            return 'stale';
        }

        $this->conflictRecorder->record($transaction, $match);
        $this->autoRuleService->applyPlan($plan, $transaction);
        $this->entityManager->persist(new AuditLog(
            (string) $transaction->getCompany()->getId(), CashTransaction::class, (string) $transaction->getId(), AuditLogAction::UPDATE,
            $plan->auditDiff($runId, $mode), $actorId,
        ));
        $this->dispatchGuard->suppress(function () use ($transaction): void {
            $this->splitSynchronizer->sync($transaction, CashTransactionSplitSource::AUTO);
            $this->entityManager->flush();
        }, $plan);

        return 'applied';
    }
}

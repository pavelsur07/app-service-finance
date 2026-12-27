<?php

declare(strict_types=1);

namespace App\Cash\Application\Transaction;

use App\Cash\Application\Review\CloseCashCategoryReviewAction;
use App\Cash\Application\Service\AutoRule\AutoRuleDispatchGuard;
use App\Cash\Application\Service\CashSettlementSourceLifecycle;
use App\Cash\Application\Service\Category\CashflowCategoryTreeBuilder;
use App\Cash\Application\Service\Transaction\CashAssignmentWriter;
use App\Cash\Application\Service\Transaction\CashTransactionService;
use App\Cash\Domain\Event\CashTransactionsChanged;
use App\Cash\Enum\Transaction\CashAssignmentObstacle;
use App\Cash\Exception\CashAssignmentConflictException;
use App\Cash\Exception\CashAssignmentNotFoundException;
use App\Cash\Infrastructure\Query\CashAssignmentBatchQuery;
use App\Cash\Infrastructure\Query\CashAssignmentBatchStore;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Cash\Repository\Transfer\CashTransferRepository;
use App\Company\Entity\Company;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Применяет план целиком или не применяет вовсе. Повтор с тем же ключом и составом возвращает прежний результат.
 * Порядок блокировок: компания → план → операции по ID.
 *
 * @phpstan-import-type View from CashAssignmentBatchQuery
 */
final readonly class ConfirmCashAssignmentAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private CashTransactionRepository $repository,
        private CashTransferRepository $transfers,
        private CashTransactionService $transactions,
        private CashSettlementSourceLifecycle $lifecycle,
        private CashAssignmentWriter $writer,
        private CashAssignmentBatchStore $store,
        private CashAssignmentBatchQuery $query,
        private AutoRuleDispatchGuard $guard,
        private EventDispatcherInterface $events,
    ) {
    }

    /**
     * @param list<string> $ids
     *
     * @return View
     */
    public function __invoke(Company $company, string $actorId, string $planId, string $key, array $ids): array
    {
        $companyId = (string) $company->getId();
        $ids = array_values(array_unique(array_map(strtolower(...), $ids)));
        sort($ids);
        /** @var bool $applied */
        $applied = $this->guard->suppress(fn (): mixed => $this->em->wrapInTransaction(
            fn (): bool => $this->apply($company, $companyId, $actorId, $planId, strtolower($key), $ids),
        ));
        if ($applied) {
            $this->events->dispatch(new CashTransactionsChanged($companyId));
        }

        return $this->query->find($companyId, $actorId, $planId) ?? throw new \LogicException('Подтверждённый пакет не найден.');
    }

    /** @param list<string> $ids */
    private function apply(Company $company, string $companyId, string $actorId, string $planId, string $key, array $ids): bool
    {
        CloseCashCategoryReviewAction::lock($this->em, $companyId);
        $this->lifecycle->lockCompany($company);
        $plan = $this->store->lock($companyId, $actorId, $planId) ?? throw new CashAssignmentNotFoundException();
        if ($this->store->isKeyUsedByAnother($companyId, $planId, $key)) {
            throw new CashAssignmentConflictException('Этот запрос уже использован для другого назначения.');
        }
        if (null !== $plan['confirmed_at']) {
            if ($plan['confirm_key'] === $key && array_keys($this->store->items($companyId, $planId, true)) === $ids) {
                return false;
            }
            throw new CashAssignmentConflictException('План уже применён. Обновите список.');
        }
        $planned = $this->store->items($companyId, $planId);
        if ([] === $ids || [] !== array_diff($ids, array_keys($planned))) {
            throw new CashAssignmentConflictException('Состав отличается от подготовленного плана. Обновите список.');
        }
        $category = $this->transactions->resolveAssignableCategory($plan['category_id'], $companyId);
        if ($category->getName() !== $plan['category_name'] || CashflowCategoryTreeBuilder::flow($category) !== $plan['category_flow']) {
            throw new CashAssignmentConflictException('Статью изменили после просмотра. Подготовьте назначение заново.');
        }

        $rows = $this->repository->findForAssignment($ids, $companyId, true);
        $transferIds = [];
        foreach ($this->transfers->findByTransactionIdsAndCompanyId($ids, $companyId) as $transfer) {
            $transferIds[(string) $transfer->getSourceTransaction()->getId()] = true;
            $transferIds[(string) $transfer->getTargetTransaction()->getId()] = true;
        }
        $conflicts = [];
        foreach ($ids as $id) {
            $tx = $rows[$id] ?? null;
            $obstacle = null === $tx ? CashAssignmentObstacle::DELETED : CashAssignmentObstacle::toAssign($tx, isset($transferIds[$id]));
            if (null === $obstacle && null !== $tx && CashAssignmentWriter::fingerprint($tx) !== $planned[$id]['fingerprint']) {
                $obstacle = CashAssignmentObstacle::CHANGED;
            }
            if (null !== $obstacle) {
                $conflicts[$id] = $obstacle->message();
            }
        }
        if ([] !== $conflicts) {
            throw new CashAssignmentConflictException('Операции изменились после просмотра. Ничего не назначено.', $conflicts);
        }

        $links = $this->writer->links($companyId, $rows);
        $done = [];
        foreach ($rows as $id => $tx) {
            $previous = $this->writer->assign($tx, $category, $links[$id]);
            $done[] = ['transaction_id' => $id, 'previous' => $previous, 'after_fingerprint' => CashAssignmentWriter::fingerprint($tx)];
        }
        // Остатки не пересчитываются: статья на них не влияет.
        $this->em->flush();
        $this->store->confirm($companyId, $planId, $key, $done);

        return true;
    }
}

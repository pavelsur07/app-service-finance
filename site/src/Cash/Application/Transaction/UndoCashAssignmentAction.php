<?php

declare(strict_types=1);

namespace App\Cash\Application\Transaction;

use App\Cash\Application\Review\CloseCashCategoryReviewAction;
use App\Cash\Application\Service\AutoRule\AutoRuleDispatchGuard;
use App\Cash\Application\Service\CashSettlementSourceLifecycle;
use App\Cash\Application\Service\Transaction\CashAssignmentWriter;
use App\Cash\Domain\Event\CashTransactionsChanged;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\Transaction\CashAssignmentObstacle;
use App\Cash\Exception\CashAssignmentConflictException;
use App\Cash\Exception\CashAssignmentNotFoundException;
use App\Cash\Infrastructure\Query\CashAssignmentBatchQuery;
use App\Cash\Infrastructure\Query\CashAssignmentBatchStore;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Cash\Repository\Transfer\CashTransferRepository;
use App\Company\Entity\Company;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Отменяет последнее назначение пользователя целиком: прежняя статья и её источник. Любое препятствие
 * останавливает всю отмену. Повтор отменённого возвращает прежний результат.
 *
 * @phpstan-import-type View from CashAssignmentBatchQuery
 * @phpstan-import-type Item from CashAssignmentBatchStore
 */
final readonly class UndoCashAssignmentAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private CashTransactionRepository $repository,
        private CashTransferRepository $transfers,
        private CashflowCategoryRepository $categories,
        private CashSettlementSourceLifecycle $lifecycle,
        private CashAssignmentWriter $writer,
        private CashAssignmentBatchStore $store,
        private CashAssignmentBatchQuery $query,
        private AutoRuleDispatchGuard $guard,
        private EventDispatcherInterface $events,
    ) {
    }

    /** @return View */
    public function __invoke(Company $company, string $actorId, string $batchId): array
    {
        $companyId = (string) $company->getId();
        // Правила и ИИ не должны тут же назначить статью заново.
        /** @var bool $undone */
        $undone = $this->guard->suppress(fn (): mixed => $this->em->wrapInTransaction(
            fn (): bool => $this->undo($company, $companyId, $actorId, $batchId),
        ));
        if ($undone) {
            $this->events->dispatch(new CashTransactionsChanged($companyId));
        }

        return $this->query->find($companyId, $actorId, $batchId) ?? throw new \LogicException('Отменённый пакет не найден.');
    }

    private function undo(Company $company, string $companyId, string $actorId, string $batchId): bool
    {
        CloseCashCategoryReviewAction::lock($this->em, $companyId);
        $this->lifecycle->lockCompany($company);
        $batch = $this->store->lock($companyId, $actorId, $batchId);
        if (null === $batch || null === $batch['confirmed_at']) {
            throw new CashAssignmentNotFoundException();
        }
        if (($this->store->last($companyId, $actorId)['id'] ?? null) !== $batch['id']) {
            throw new CashAssignmentConflictException('Отменить можно только последнее назначение.');
        }
        if (null !== $batch['undone_at']) {
            return false;
        }

        $items = $this->store->items($companyId, $batchId, true);
        $ids = array_keys($items);
        $rows = $this->repository->findForAssignment($ids, $companyId, true);
        $transferIds = [];
        foreach ($this->transfers->findByTransactionIdsAndCompanyId($ids, $companyId) as $transfer) {
            $transferIds[(string) $transfer->getSourceTransaction()->getId()] = true;
            $transferIds[(string) $transfer->getTargetTransaction()->getId()] = true;
        }
        $links = $this->writer->links($companyId, $rows);
        $previousIds = array_values(array_unique(array_filter(array_map(static fn (array $item): ?string => $item['previous']['category'] ?? null, array_values($items)))));
        $categories = [];
        foreach ([] === $previousIds ? [] : $this->categories->findBy(['id' => $previousIds, 'company' => $company]) as $category) {
            $categories[(string) $category->getId()] = $category;
        }
        $conflicts = $restore = [];
        foreach ($items as $id => $item) {
            $tx = $rows[$id] ?? null;
            $categoryId = $item['previous']['category'] ?? null;
            $category = null === $categoryId ? null : $categories[$categoryId] ?? null;
            $obstacle = null === $tx ? CashAssignmentObstacle::DELETED : $this->obstacle($tx, $item, isset($transferIds[$id]), $links[$id]);
            if (null === $obstacle && null !== $categoryId && null === $category) {
                $obstacle = CashAssignmentObstacle::CHANGED;
            }
            if (null !== $obstacle) {
                $conflicts[$id] = $obstacle->message();
            } elseif (null !== $tx) {
                $restore[] = [$tx, $category, $item['previous']['source'] ?? null];
            }
        }
        if ([] !== $conflicts) {
            throw new CashAssignmentConflictException('Отмена остановлена: операции изменились после назначения.', $conflicts);
        }
        foreach ($restore as [$tx, $category, $source]) {
            $this->writer->restore($tx, $category, $source);
        }
        $this->em->flush();
        $this->store->undo($companyId, $batchId);

        return true;
    }

    /**
     * @param Item $item
     * @param list<string> $links
     */
    private function obstacle(CashTransaction $tx, array $item, bool $isTransfer, array $links): ?CashAssignmentObstacle
    {
        // «Статья назначена» здесь не препятствие: её назначил этот пакет.
        $obstacle = CashAssignmentObstacle::toAssign($tx, $isTransfer);
        if (null !== $obstacle && CashAssignmentObstacle::ASSIGNED !== $obstacle) {
            return $obstacle;
        }

        return match (true) {
            CashAssignmentWriter::fingerprint($tx) !== $item['after_fingerprint'] => CashAssignmentObstacle::CHANGED,
            $links !== ($item['previous']['links'] ?? []) => CashAssignmentObstacle::LINKED,
            default => null,
        };
    }
}

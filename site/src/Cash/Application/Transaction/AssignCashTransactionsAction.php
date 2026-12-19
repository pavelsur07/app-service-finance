<?php

declare(strict_types=1);

namespace App\Cash\Application\Transaction;

use App\Cash\Application\DTO\CashTransactionDTO;
use App\Cash\Application\Review\CloseCashCategoryReviewAction;
use App\Cash\Application\Service\Accounts\DailyBalanceRecalculator;
use App\Cash\Application\Service\AutoRule\AutoRuleDispatchGuard;
use App\Cash\Application\Service\CashSettlementSourceLifecycle;
use App\Cash\Application\Service\Transaction\CashTransactionCategoryChanger;
use App\Cash\Application\Service\Transaction\CashTransactionService;
use App\Cash\Domain\Event\CashTransactionsChanged;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\Transaction\CashflowCategoryStatus;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Entity\Company;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Entity\AuditLog;
use App\Shared\Enum\AuditLogAction;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/** @phpstan-type Value string|array{project_id:string,center_id:string}|null */
final readonly class AssignCashTransactionsAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private CashTransactionRepository $repository,
        private CashTransactionService $transactions,
        private CashSettlementSourceLifecycle $lifecycle,
        private CashTransactionCategoryChanger $changer,
        private UpdateCashTransactionAction $update,
        private DailyBalanceRecalculator $balances,
        private AutoRuleDispatchGuard $guard,
        private AuditContextProvider $audit,
        private EventDispatcherInterface $events,
    ) {
    }

    /**
     * @param list<mixed> $items
     *
     * @return array{changed:int,previous:list<array{id:string,value:Value}>}
     */
    public function __invoke(Company $company, string $field, array $items): array
    {
        $companyId = (string) $company->getId();
        $byId = [];
        foreach ($items as $item) {
            if (!is_array($item) || !is_string($item['id'] ?? null) || !Uuid::isValid($item['id']) || !array_key_exists('value', $item) || !array_key_exists('expected', $item) || isset($byId[strtolower($item['id'])])) {
                throw new \DomainException('Проверьте список операций и исходные значения.');
            }
            $byId[strtolower($item['id'])] = $item;
        }
        ksort($byId);
        $previous = $this->em->wrapInTransaction(function () use ($company, $companyId, $field, $byId): array {
            CloseCashCategoryReviewAction::lock($this->em, $companyId);
            $this->lifecycle->lockCompany($company);
            $locked = [];
            foreach ($byId as $id => $item) {
                $tx = $this->repository->findOneByIdAndCompanyId($id, $companyId) ?? throw new \DomainException('Операция недоступна.');
                $this->lifecycle->lockWithComposition($tx);
                $locked[$id] = $tx;
            }
            $previous = [];
            $from = [];
            foreach ($locked as $id => $tx) {
                try {
                    $this->transactions->assertNotLockedForCompany($company, $tx->getOccurredAt());
                    $this->transactions->assertStandaloneTransaction($tx);
                    if ($tx->isDeleted() || $tx->getSplits()->count() > 1) {
                        throw new \DomainException('Удалённую или разбитую операцию изменить нельзя.');
                    }
                    $old = match ($field) {
                        'category' => $tx->getSingleSplitCategory()?->getId(),
                        'counterparty' => $tx->getCounterparty()?->getId(),
                        'project' => $this->pair($tx),
                        default => throw new \DomainException('Неизвестное поле.'),
                    };
                    if ($old !== self::value($field, $byId[$id]['expected'])) {
                        throw new \DomainException('Операция уже изменена. Обновите список.');
                    }
                    $value = self::value($field, $byId[$id]['value']);
                    if ($old === $value) {
                        continue;
                    }
                    $this->guard->suppress(fn () => $this->apply($tx, $field, $value, $old));
                    $previous[] = ['id' => $id, 'value' => $old];
                    $account = (string) $tx->getMoneyAccount()->getId();
                    $from[$account] = min($from[$account] ?? $tx->getOccurredAt(), $tx->getOccurredAt());
                } catch (\DomainException $e) {
                    throw new \DomainException($tx->getOccurredAt()->format('d.m.Y').' — '.$e->getMessage(), 0, $e);
                }
            }
            $this->em->flush();
            ksort($from);
            foreach ($from as $account => $date) {
                $this->balances->recalcRange($company, $date->setTime(0, 0), new \DateTimeImmutable('today'), [$account]);
            }

            return $previous;
        });
        if ([] !== $previous) {
            $this->events->dispatch(new CashTransactionsChanged($companyId));
        }

        return ['changed' => count($previous), 'previous' => $previous];
    }

    /** @return array{project_id:string,center_id:string}|null */
    private function pair(CashTransaction $tx): ?array
    {
        $project = $tx->getProjectDirection()?->getId();
        $center = $tx->getResponsibilityCenterId();
        if (null === $project && null === $center) {
            return null;
        }
        if (null === $project || null === $center) {
            throw new \DomainException('Сначала исправьте неполную пару проекта и ЦФО в форме операции.');
        }

        return ['project_id' => $project, 'center_id' => $center];
    }

    /** @return Value */
    private static function value(string $field, mixed $value): string|array|null
    {
        if (null === $value) {
            return null;
        }
        if ('project' !== $field && is_string($value) && Uuid::isValid($value)) {
            return strtolower($value);
        }
        if ('project' === $field && is_array($value) && is_string($value['project_id'] ?? null) && is_string($value['center_id'] ?? null) && Uuid::isValid($value['project_id']) && Uuid::isValid($value['center_id'])) {
            return ['project_id' => strtolower($value['project_id']), 'center_id' => strtolower($value['center_id'])];
        }
        throw new \DomainException('Неверное значение поля.');
    }

    /**
     * @param Value $value
     * @param Value $old
     */
    private function apply(CashTransaction $tx, string $field, string|array|null $value, string|array|null $old): void
    {
        $companyId = (string) $tx->getCompany()->getId();
        if ('category' === $field) {
            \assert(!is_array($value));
            $category = $this->transactions->resolveCategory($value, $companyId);
            if ($category && (CashflowCategoryStatus::ACTIVE !== $category->getStatus() || !$category->getChildren()->isEmpty())) {
                throw new \DomainException('Выберите действующую конечную статью.');
            }
            // Аудит статьи пишет CashTransactionSplitSynchronizer.
            $this->changer->change($tx, $value, true);

            return;
        }
        $dto = CashTransactionDTO::fromTransaction($tx);
        if ('counterparty' === $field) {
            \assert(!is_array($value));
            $dto->counterpartyId = $value;
            $diff = ['counterparty' => [$old, $value]];
        } else {
            \assert(!is_string($value));
            if (null !== $value && !$this->transactions->resolveProjectDirection($value['project_id'], $companyId)->getChildren()->isEmpty()) {
                throw new \DomainException('Выберите конечный проект.');
            }
            \assert(!is_string($old));
            $diff = [
                'projectDirection' => [$old['project_id'] ?? null, $value['project_id'] ?? null],
                'responsibilityCenterId' => [$old['center_id'] ?? null, $value['center_id'] ?? null],
            ];
            $dto->projectDirectionId = $value['project_id'] ?? null;
            $dto->responsibilityCenterId = $value['center_id'] ?? null;
        }
        $this->em->persist(new AuditLog($companyId, CashTransaction::class, (string) $tx->getId(), AuditLogAction::UPDATE, $diff, $this->audit->getActorUserId()));
        ($this->update)($tx, $dto, batch: true, clearPair: 'project' === $field && null === $value);
    }
}

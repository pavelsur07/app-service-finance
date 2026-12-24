<?php

declare(strict_types=1);

namespace App\Cash\Application;

use App\Cash\Application\DTO\CashTransactionDTO;
use App\Cash\Domain\Event\CashTransactionsChanged;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Exception\PartnerTransactionAlreadySavedException;
use App\Company\Facade\PartnerAccessFacadeInterface;
use App\Company\Security\AccessLevel;
use App\Shared\Domain\ValueObject\Money;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class AddPartnerTransactionAction
{
    public function __construct(
        private PartnerAccessFacadeInterface $access,
        private \App\Cash\Repository\Transaction\CashTransactionRepository $transactions,
        private AddCashTransactionAction $create,
        private EntityManagerInterface $em,
        private EventDispatcherInterface $events,
    ) {
    }

    public function __invoke(CashTransactionDTO $dto, string $actor, string $scope): void
    {
        $this->em->getConnection()->transactional(function () use ($dto, $actor, $scope): void {
            if (AccessLevel::WRITE !== $this->access->level($actor, $dto->companyId, $scope, true)) {
                throw new AccessDeniedException();
            }
            $saved = null === $dto->idempotencyKey ? null : $this->transactions->findOneByIdAndCompanyId($dto->idempotencyKey, $dto->companyId);
            if (null !== $saved) {
                if (!$this->isSameEntry($dto, $saved)) {
                    throw PartnerTransactionAlreadySavedException::forTransaction($saved);
                }

                return;
            }
            $this->create->createInCurrentTransaction($dto);
            $this->em->flush();
            $this->access->recordEntry($actor, $dto->companyId, $scope);
        });
        $this->events->dispatch(new CashTransactionsChanged($dto->companyId));
    }

    /**
     * Повтор ли это той же операции. Незаполненные статья, проект, ЦФО и контрагент расхождением не считаются:
     * их подставляют при записи и автоправила.
     */
    private function isSameEntry(CashTransactionDTO $dto, CashTransaction $transaction): bool
    {
        $saved = CashTransactionDTO::fromTransaction($transaction);

        foreach (['cashflowCategoryId', 'projectDirectionId', 'responsibilityCenterId', 'counterpartyId'] as $field) {
            if (null !== $dto->{$field} && $dto->{$field} !== $saved->{$field}) {
                return false;
            }
        }

        return $dto->moneyAccountId === $saved->moneyAccountId
            && $dto->direction === $saved->direction
            && $dto->occurredAt->format('Y-m-d') === $saved->occurredAt->format('Y-m-d')
            && $dto->description === $saved->description
            && Money::fromString((string) $dto->amount, $saved->currency)->equals(Money::fromString((string) $saved->amount, $saved->currency));
    }
}

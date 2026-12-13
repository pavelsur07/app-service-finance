<?php

declare(strict_types=1);

namespace App\Cash\Application;

use App\Cash\Application\DTO\CashTransactionDTO;
use App\Cash\Domain\Event\CashTransactionsChanged;
use App\Company\Facade\PartnerAccessFacadeInterface;
use App\Company\Security\AccessLevel;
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
            if (null !== $dto->idempotencyKey && null !== $this->transactions->findOneByIdAndCompanyId($dto->idempotencyKey, $dto->companyId)) {
                return;
            }
            $this->create->createInCurrentTransaction($dto);
            $this->em->flush();
            $this->access->recordEntry($actor, $dto->companyId, $scope);
        });
        $this->events->dispatch(new CashTransactionsChanged($dto->companyId));
    }
}

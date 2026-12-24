<?php

declare(strict_types=1);

namespace App\Cash\Application;

use App\Cash\Application\DTO\CashTransactionDTO;
use App\Cash\Domain\Event\CashTransactionsChanged;
use App\Cash\Exception\PartnerTransactionAlreadySavedException;
use App\Company\Facade\PartnerAccessFacadeInterface;
use App\Company\Security\AccessLevel;
use App\Shared\Domain\ValueObject\Money;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class AddPartnerTransactionAction
{
    private const string FINGERPRINT = 'partner_entry_fingerprint';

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
            $fingerprint = $this->fingerprint($dto);
            $saved = null === $dto->idempotencyKey ? null : $this->transactions->findOneByIdAndCompanyId($dto->idempotencyKey, $dto->companyId);
            if (null !== $saved) {
                // Без отпечатка — операция записана до его появления.
                if ($fingerprint !== ($saved->getRawData()[self::FINGERPRINT] ?? $fingerprint)) {
                    throw PartnerTransactionAlreadySavedException::forTransaction($saved);
                }

                return;
            }
            $dto->rawData = [self::FINGERPRINT => $fingerprint];
            $this->create->createInCurrentTransaction($dto);
            $this->em->flush();
            $this->access->recordEntry($actor, $dto->companyId, $scope);
        });
        $this->events->dispatch(new CashTransactionsChanged($dto->companyId));
    }

    /**
     * Отпечаток ввода. Сверять с самой операцией нельзя: автоправила и клиент меняют её после записи.
     */
    private function fingerprint(CashTransactionDTO $dto): string
    {
        return hash('sha256', json_encode([
            $dto->moneyAccountId,
            $dto->direction->value,
            Money::fromString((string) $dto->amount, $dto->currency)->amountMinor(),
            $dto->occurredAt->format('Y-m-d'),
            $dto->description,
            $dto->cashflowCategoryId,
            $dto->projectDirectionId,
            $dto->responsibilityCenterId,
            $dto->counterpartyId,
        ], \JSON_THROW_ON_ERROR));
    }
}

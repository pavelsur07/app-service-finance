<?php

declare(strict_types=1);

namespace App\Finance\Application;

use App\Finance\Application\Service\PLRegisterUpdater;
use App\Finance\Repository\DocumentRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final readonly class RestoreDocumentAction
{
    public function __construct(
        private readonly \App\Deals\Facade\DealsFacade $deals,
        private readonly Service\FinanceSettlementSourceLifecycle $settlementLifecycle,
        private DocumentRepository $documentRepository,
        private \App\Payroll\Facade\PayrollFacadeInterface $payroll,
        private EntityManagerInterface $entityManager,
        private PLRegisterUpdater $plRegisterUpdater,
    ) {
    }

    public function __invoke(string $companyId, string $documentId): void
    {
        // Проверка остатка, восстановление и регистр — один commit под блокировкой строки
        // транзакции ДДС: параллельное создание документа на тот же остаток ждёт его.
        $this->entityManager->wrapInTransaction(function () use ($companyId, $documentId): void {
            $document = $this->documentRepository->findByIdAndCompany($documentId, $companyId)
                ?? throw new \DomainException('Документ ОПиУ не найден.');

            $document->assertNotManagedRevision();
            if (!$document->isDeleted()) {
                return;
            }

            $this->entityManager->lock($document->getCompany(), LockMode::PESSIMISTIC_READ);
            $cashTransaction = $document->getCashTransaction();
            if (null !== $cashTransaction) {
                $this->entityManager->lock($cashTransaction, LockMode::PESSIMISTIC_WRITE);
                // Остаток — по свежей коллекции документов, а не по загруженной до блокировки.
                $this->entityManager->refresh($cashTransaction);
                $this->deals->assertCashAvailable((string) $document->getCompany()->getId(), (string) $cashTransaction->getId());
                if ($cashTransaction->includesSalaryPayment() && $this->payroll->hasPostedSheet((string) $document->getCompany()->getId())) {
                    throw new \DomainException('Зарплата учитывается в ОПиУ по ведомостям. Выплата отражается только в ДДС.');
                }
            }

            $this->settlementLifecycle->changing($document);
            if (Service\DocumentPlContribution::hasRefund($document)) {
                throw new \DomainException('Восстановить сторно отдельно нельзя. Проверьте оплату и подтвердите сторно в карточке возврата ДДС.');
            }
            $documentAmount = $document->getTotalAmount();
            if (null !== $cashTransaction && $documentAmount > 0.0) {
                $cashTransaction->assertCanAllocateAmount($documentAmount);
            }

            $document->restore();
            $cashTransaction?->recalculateAllocatedAmount();

            $this->entityManager->flush();

            $day = $document->getDate()->setTime(0, 0);
            $this->plRegisterUpdater->recalcRange($document->getCompany(), $day, $day);
        });

        $this->plRegisterUpdater->invalidateCacheForCompanyId($companyId);
    }
}

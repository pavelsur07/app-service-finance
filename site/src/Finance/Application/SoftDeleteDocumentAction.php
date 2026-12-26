<?php

declare(strict_types=1);

namespace App\Finance\Application;

use App\Finance\Application\Service\PLRegisterUpdater;
use App\Finance\Entity\Document;
use App\Finance\Repository\DocumentRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final readonly class SoftDeleteDocumentAction
{
    public function __construct(
        private readonly Service\FinanceSettlementSourceLifecycle $settlementLifecycle,
        private DocumentRepository $documentRepository,
        private EntityManagerInterface $entityManager,
        private PLRegisterUpdater $plRegisterUpdater,
    ) {
    }

    public function __invoke(
        string $companyId,
        string $documentId,
        ?string $actorUserId = null,
        ?string $reason = null,
    ): void {
        $this->remove($companyId, $documentId, $actorUserId, $reason, false);
    }

    public function cancelPayroll(string $companyId, string $documentId, string $actor): void
    {
        $this->remove($companyId, $documentId, $actor, 'Отмена начисления ЗП', true);
    }

    public function cancelDealSale(string $companyId, string $documentId, string $actor): void
    {
        $this->remove($companyId, $documentId, $actor, 'Отмена реализации', false, true);
    }

    private function remove(string $companyId, string $documentId, ?string $actorUserId, ?string $reason, bool $payroll, bool $sale = false): void
    {
        // Документ, распределённая сумма транзакции ДДС и регистр — один commit: повтор после сбоя
        // не застаёт удалённый документ с непересчитанным регистром.
        $this->entityManager->wrapInTransaction(function () use ($companyId, $documentId, $actorUserId, $reason, $payroll, $sale): void {
            $document = $this->documentRepository->findByIdAndCompany($documentId, $companyId)
                ?? throw new \DomainException('Документ ОПиУ не найден.');

            if ($sale !== (\App\Finance\Enum\PLDocumentSource::DEALS === $document->getSource())) {
                throw new \DomainException('Реализация изменяется через сделку.');
            }
            if ($payroll !== (\App\Finance\Enum\PLDocumentSource::PAYROLL === $document->getSource())) {
                throw new \DomainException('Проверьте источник документа. Начисления изменяются через ведомость зарплаты.');
            }
            if ($document->isDeleted()) {
                return;
            }

            $this->entityManager->lock($document->getCompany(), LockMode::PESSIMISTIC_READ);
            $this->lockCashTransaction($document);
            $this->settlementLifecycle->changing($document);

            $document->markDeleted($actorUserId, $reason);
            $document->getCashTransaction()?->recalculateAllocatedAmount();

            $this->entityManager->flush();

            $day = $document->getDate()->setTime(0, 0);
            $this->plRegisterUpdater->recalcRange($document->getCompany(), $day, $day);
        });

        $this->plRegisterUpdater->invalidateCacheForCompanyId($companyId);
    }

    /**
     * Строка транзакции ДДС — под FOR UPDATE и перечитана: распределённая сумма считается по
     * свежей коллекции документов, а не по загруженной до параллельного создания документа.
     */
    private function lockCashTransaction(Document $document): void
    {
        $cashTransaction = $document->getCashTransaction();
        if (null === $cashTransaction) {
            return;
        }

        $this->entityManager->lock($cashTransaction, LockMode::PESSIMISTIC_WRITE);
        $this->entityManager->refresh($cashTransaction);
    }
}

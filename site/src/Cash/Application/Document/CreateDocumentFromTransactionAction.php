<?php

declare(strict_types=1);

namespace App\Cash\Application\Document;

use App\Cash\Application\DTO\CreateDocumentCommand;
use App\Cash\Application\DTO\CreateDocumentResult;
use App\Cash\Application\Service\Document\RefundPlGuard;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Finance\Facade\FinanceFacade;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Документ ОПиУ на остаток транзакции ДДС. Проверка остатка, документ и пересчёт регистра — одна
 * транзакция под блокировкой строки транзакции ДДС: параллельный или повторный запрос ждёт
 * commit первого и видит остаток 0, а не создаёт второй документ на тот же остаток.
 */
final class CreateDocumentFromTransactionAction
{
    public function __construct(
        private readonly \App\Deals\Facade\DealsFacade $deals,
        private readonly \App\Payroll\Facade\PayrollFacadeInterface $payroll,
        private readonly FinanceFacade $financeFacade,
        private readonly RefundPlGuard $refunds,
        private readonly EntityManagerInterface $entityManager,
        private readonly CashTransactionRepository $transactions,
        private readonly \App\Cash\Application\Service\Transaction\CashTransactionService $transactionService,
    ) {
    }

    /** @param string|null $expenseMonth месяц расхода (Y-m); null — месяц оплаты */
    public function __invoke(CashTransaction $tx, bool $confirmed, ?string $expenseMonth = null): CreateDocumentResult
    {
        $companyId = (string) $tx->getCompany()->getId();
        $transactionId = (string) $tx->getId();

        try {
            $result = $this->entityManager->wrapInTransaction(function () use ($companyId, $transactionId, $confirmed, $expenseMonth): CreateDocumentResult {
                // Остаток считается по документам транзакции. Вызывающий уже загрузил транзакцию и,
                // возможно, её документы до блокировки — сбрасываем identity map и читаем заново
                // под FOR UPDATE, иначе ожидавший запрос проверит остаток по устаревшей коллекции.
                $this->entityManager->clear();
                $this->entityManager->refresh($this->transactionService->resolveCompany($companyId), LockMode::PESSIMISTIC_READ);
                $tx = $this->transactions->findOneByIdAndCompanyIdForUpdate($transactionId, $companyId)
                    ?? throw new \App\Cash\Exception\CashTransactionNotFoundException();

                if ($tx->getSplits()->count() > 1) {
                    throw new \App\Cash\Exception\CashTransactionMultiSplitException();
                }
                $this->transactionService->assertStandaloneTransaction($tx);
                $this->deals->assertCashAvailable($companyId, $transactionId);
                $this->refunds->assertStandalone($tx);
                $this->transactionService->assertNotLockedForCompany($tx->getCompany(), $tx->getOccurredAt());

                $date = self::documentDate($tx->getOccurredAt(), $expenseMonth);
                $this->transactionService->assertNotLockedForCompany($tx->getCompany(), $date);

                return $this->create($tx, $confirmed, $date);
            });
        } catch (\DomainException $exception) {
            throw new \App\Cash\Exception\CashDocumentOperationException($exception->getMessage(), $exception);
        }

        if (null !== $result->documentId) {
            $this->financeFacade->invalidatePLRegisterCache($companyId);
        }

        return $result;
    }

    private static function documentDate(\DateTimeImmutable $paidAt, ?string $expenseMonth): \DateTimeImmutable
    {
        return null === $expenseMonth || $paidAt->format('Y-m') === $expenseMonth
            ? $paidAt
            : new \DateTimeImmutable('last day of '.$expenseMonth);
    }

    private function create(CashTransaction $tx, bool $confirmed, \DateTimeImmutable $date): CreateDocumentResult
    {
        // Операцию могли удалить, пока было открыто подтверждение: проверка — после чтения под FOR UPDATE.
        if ($tx->isDeleted()) {
            throw new \DomainException('Операция удалена — документ ОПиУ по ней не создаётся.');
        }

        if ($tx->isTransfer()) {
            throw new \DomainException('Для переводов нельзя создать документ ОПиУ.');
        }

        if (!$tx->getRemainingMoney()->isPositive()) {
            throw new \DomainException('Транзакция уже полностью разнесена.');
        }

        $category = $tx->getSingleSplitCategory();
        if (null === $category) {
            throw new \DomainException('Для транзакции не задана категория ДДС.');
        }
        if (!$category->isAllowPlDocument()) {
            throw new \DomainException('Для этой категории ДДС создание документов ОПиУ запрещено.');
        }
        if ($category->isSalaryPayment() && $this->payroll->hasPostedSheet((string) $category->getCompany()->getId())) {
            throw new \DomainException('Зарплата учитывается в ОПиУ по ведомостям. Выплата отражается только в ДДС.');
        }
        $plCategory = $category->getPlCategory();
        $hasPLCategory = (null !== $plCategory);

        $amount = $tx->getRemainingMoney()->toDecimalString();

        if ($hasPLCategory) {
            $command = new CreateDocumentCommand(
                cashTransactionId: $tx->getId(),
                occurredAt: $date,
                amount: $amount,
                counterpartyId: $tx->getCounterparty()?->getId(),
                projectDirectionId: $tx->getProjectDirection()?->getId(),
                responsibilityCenterId: $tx->getResponsibilityCenterId(),
                plCategoryId: $plCategory->getId(),
                createdWithViolation: false,
            );

            $documentId = $this->financeFacade->createDocumentFromCashTransaction(
                $tx->getCompany()->getId(),
                $tx,
                $command,
            );

            $this->entityManager->flush();
            $this->financeFacade->updatePLRegisterForDocument($documentId);

            return new CreateDocumentResult(
                needsConfirmation: false,
                documentId: $documentId,
                hasViolation: false,
                warningMessage: '',
            );
        }

        if (!$confirmed) {
            return new CreateDocumentResult(
                needsConfirmation: true,
                documentId: null,
                hasViolation: false,
                warningMessage: 'У категории ДДС не задана категория ОПиУ. '
                    .'Документ будет создан с частично заполненными данными — '
                    .'дата, сумма, контрагент, проект. '
                    .'Категорию ОПиУ нужно будет указать вручную.',
            );
        }

        $command = new CreateDocumentCommand(
            cashTransactionId: $tx->getId(),
            occurredAt: $date,
            amount: $amount,
            counterpartyId: $tx->getCounterparty()?->getId(),
            projectDirectionId: $tx->getProjectDirection()?->getId(),
            responsibilityCenterId: $tx->getResponsibilityCenterId(),
            plCategoryId: null,
            createdWithViolation: true,
        );

        $documentId = $this->financeFacade->createDocumentFromCashTransaction(
            $tx->getCompany()->getId(),
            $tx,
            $command,
        );

        $this->entityManager->flush();
        $this->financeFacade->updatePLRegisterForDocument($documentId);

        return new CreateDocumentResult(
            needsConfirmation: false,
            documentId: $documentId,
            hasViolation: true,
            warningMessage: '',
        );
    }
}

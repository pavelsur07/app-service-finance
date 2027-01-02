<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\Document;

use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Company\Entity\ProjectDirection;
use App\Company\Facade\CompanyFacade;
use App\Finance\Entity\Document;
use App\Finance\Entity\DocumentOperation;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\DocumentType;
use App\Finance\Facade\FinanceFacade;
use App\Shared\Domain\ValueObject\Money;
use Ramsey\Uuid\Uuid;

class CashTransactionToDocumentService
{
    public function __construct(
        private readonly \App\Deals\Facade\DealsFacade $deals,
        private readonly \App\Payroll\Facade\PayrollFacadeInterface $payroll,
        private FinanceFacade $financeFacade,
        private CompanyFacade $companyFacade,
    ) {
    }

    /** Вызывать после изменения состава под блокировкой компании и операции. */
    public function assertSalaryReclassification(CashTransaction $transaction, bool $wasSalary): void
    {
        if ($wasSalary || !$transaction->includesSalaryPayment()) {
            return;
        }
        foreach ($transaction->getDocuments() as $document) {
            if (!$document->isDeleted() && \App\Finance\Enum\DocumentStatus::ACTIVE === $document->getStatus()) {
                if ($this->payroll->hasPostedSheet((string) $transaction->getCompany()->getId())) {
                    throw new \DomainException('Перед переносом выплаты в зарплату проверьте связанный документ ОПиУ и исключите двойной расход.');
                }

                return;
            }
        }
    }

    /**
     * По умолчанию разносит весь остаток. Для сторно берёт аналитику исходного документа.
     */
    public function createFromCashTransaction(CashTransaction $transaction, ?string $amount = null, ?Document $source = null): Document
    {
        $this->deals->assertCashAvailable((string) $transaction->getCompany()->getId(), (string) $transaction->getId());
        $remaining = null === $amount ? $transaction->getRemainingMoney() : Money::fromString($amount, $transaction->getCurrency());
        $transaction->assertCanAllocate($remaining);

        return $this->createDocument($transaction, $remaining, $source);
    }

    /**
     * Обновляет регистр ОПиУ по сохранённому документу. Вызывать после flush():
     * регистр читает документ из БД (см. DecideRefundPlAction).
     */
    public function updatePlRegister(Document $document): void
    {
        $this->financeFacade->updatePLRegisterForDocument((string) $document->getId());
    }

    /**
     * Сбрасывает кэш дашборда после commit транзакции, в которой обновлён регистр.
     */
    public function invalidatePlRegisterCache(string $companyId): void
    {
        $this->financeFacade->invalidatePLRegisterCache($companyId);
    }

    private function resolvePlCategoryForCashflowCategory(CashflowCategory $category): ?PLCategory
    {
        return $category->getPlCategory();
    }

    private function createDocument(CashTransaction $transaction, Money $amount, ?Document $source): Document
    {
        $category = $transaction->getSingleSplitCategory();
        if (!$category instanceof CashflowCategory) {
            throw new \DomainException('Для транзакции не задана категория ДДС.');
        }

        if ($category->isSalaryPayment() && $this->payroll->hasPostedSheet((string) $category->getCompany()->getId())) {
            throw new \DomainException('Зарплата учитывается в ОПиУ по ведомостям. Выплата отражается только в ДДС.');
        }
        if (!$category->isAllowPlDocument()) {
            throw new \DomainException('Для выбранной категории ДДС запрещено создавать документы ОПиУ.');
        }

        $line = $source?->getOperations()->first() ?: null;
        $plCategory = $line?->getCategory() ?? $this->resolvePlCategoryForCashflowCategory($category);
        if (!$plCategory instanceof PLCategory) {
            throw new \DomainException('Не настроена категория ОПиУ для выбранной категории ДДС.');
        }

        $projectDirection = null === $source ? ($this->resolveProjectDirection($transaction) ?? throw new \DomainException('Не найден системный проект "Основной".')) : ($line?->getProjectDirection() ?? $source->getProjectDirection());
        if (null !== $projectDirection) {
            $this->companyFacade->assertAllocationProjects((string) $transaction->getCompany()->getId(), [(string) $projectDirection->getId()]);
        }
        $center = null === $source ? $transaction->getResponsibilityCenterId() : ($line?->getResponsibilityCenterId() ?? $source->getResponsibilityCenterId());
        $document = new Document(Uuid::uuid4()->toString(), $transaction->getCompany());
        $document
            ->setDate($transaction->getOccurredAt())
            ->setDescription($transaction->getDescription())
            ->setType(DocumentType::CASHFLOW_EXPENSE)
            ->setCounterparty($transaction->getCounterparty())
            ->setProjectDirection($projectDirection)
            ->setResponsibilityCenterId($center)
            ->setCashTransaction($transaction);

        $operation = new DocumentOperation();
        $operation
            ->setAmount($amount->toDecimalString())
            ->setCategory($plCategory)
            ->setProjectDirection($projectDirection)
            ->setResponsibilityCenterId($center);

        $document->addOperation($operation);
        $transaction->addDocument($document);

        return $document;
    }

    public function resolveProjectDirection(CashTransaction $transaction): ?ProjectDirection
    {
        return $transaction->getProjectDirection() ?? $this->companyFacade->findDefaultProjectDirection((string) $transaction->getCompany()->getId());
    }
}

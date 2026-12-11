<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\Transaction;

use App\Cash\Application\DTO\CashTransactionDTO;
use App\Cash\Application\Transaction\UpdateCashTransactionAction;
use App\Cash\Entity\Transaction\CashTransaction;

/**
 * Смена одной статьи операции через обычную правку: закрытый период, перевод и мультиразбивка — её ошибки.
 */
final readonly class CashTransactionCategoryChanger
{
    public function __construct(private UpdateCashTransactionAction $updateTransaction)
    {
    }

    public function change(CashTransaction $tx, ?string $categoryId): void
    {
        $dto = new CashTransactionDTO();
        $dto->companyId = (string) $tx->getCompany()->getId();
        $dto->moneyAccountId = (string) $tx->getMoneyAccount()->getId();
        $dto->currency = $tx->getCurrency();
        $dto->occurredAt = $tx->getOccurredAt();
        $dto->amount = $tx->getAmount();
        $dto->direction = $tx->getDirection();
        $dto->description = $tx->getDescription();
        $dto->counterpartyId = $tx->getCounterparty()?->getId();
        $dto->projectDirectionId = $tx->getProjectDirection()?->getId();
        $dto->responsibilityCenterId = $tx->getResponsibilityCenterId();
        $dto->cashflowCategoryId = $categoryId;

        // Меняется только статья: НДС операции (в т. ч. ручной или из выписки) не пересчитывается.
        $vatRate = $tx->getVatRatePercent();
        $vatAmount = $tx->getVatAmount();
        ($this->updateTransaction)($tx, $dto);
        $tx->setVatRatePercent($vatRate);
        $tx->setVatAmount($vatAmount);
    }
}

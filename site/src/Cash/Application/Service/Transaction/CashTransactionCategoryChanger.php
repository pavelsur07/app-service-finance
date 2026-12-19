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

    public function change(CashTransaction $tx, ?string $categoryId, bool $batch = false): void
    {
        $dto = CashTransactionDTO::fromTransaction($tx);
        $dto->cashflowCategoryId = $categoryId;

        // Меняется только статья: НДС операции (в т. ч. ручной или из выписки) не пересчитывается.
        $vatRate = $tx->getVatRatePercent();
        $vatAmount = $tx->getVatAmount();
        ($this->updateTransaction)($tx, $dto, $batch);
        $tx->setVatRatePercent($vatRate);
        $tx->setVatAmount($vatAmount);
    }
}

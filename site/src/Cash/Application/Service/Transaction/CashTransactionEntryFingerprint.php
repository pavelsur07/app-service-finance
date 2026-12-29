<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\Transaction;

use App\Cash\Application\DTO\CashTransactionDTO;
use App\Shared\Domain\ValueObject\Money;

/**
 * Отпечаток ручного ввода: отличает повтор той же отправки от новых данных с прежним ключом.
 * Сверять с самой операцией нельзя: автоправила и люди меняют её после записи.
 */
final readonly class CashTransactionEntryFingerprint
{
    public function of(CashTransactionDTO $dto): string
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

<?php

declare(strict_types=1);

namespace App\Cash\Application\Transfer;

use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\ValueObject\Transfer\EffectiveExchangeRate;

/**
 * Проверенное новое состояние перевода. Внутренний тип UpdateCashTransferAction.
 *
 * @internal
 */
final readonly class CashTransferAmendment
{
    public function __construct(
        public MoneyAccount $sourceAccount,
        public MoneyAccount $targetAccount,
        public string $sourceAmount,
        public string $targetAmount,
        public \DateTimeImmutable $occurredAt,
        public ?EffectiveExchangeRate $rate,
    ) {
    }
}

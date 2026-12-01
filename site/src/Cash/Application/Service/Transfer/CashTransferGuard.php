<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\Transfer;

use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Cash\Exception\FinancePeriodLockedException;
use App\Company\Entity\Company;

/**
 * Проверки счетов и периода, общие для создания, правки, удаления и
 * восстановления перевода между счетами.
 */
final readonly class CashTransferGuard
{
    public function assertAccounts(
        MoneyAccount $sourceAccount,
        MoneyAccount $targetAccount,
        \DateTimeImmutable $occurredAt,
    ): void {
        if ($sourceAccount->getId() === $targetAccount->getId()) {
            throw new \DomainException('Счета перевода должны различаться.');
        }

        foreach ([$sourceAccount, $targetAccount] as $account) {
            if (!$account->isActive()) {
                throw new \DomainException('Переводы разрешены только между активными счетами.');
            }
            if (MoneyAccountType::CRYPTO_WALLET === $account->getType()) {
                throw new \DomainException('Криптовалютные счета не поддерживаются переводами ДДС.');
            }
            if ($occurredAt->setTime(0, 0) < $account->getOpeningBalanceDate()->setTime(0, 0)) {
                throw new \DomainException('Дата перевода не может быть раньше даты открытия счёта.');
            }
        }
    }

    public function assertPeriodIsOpen(Company $company, \DateTimeImmutable $occurredAt): void
    {
        $lock = $company->getFinanceLockBefore()?->setTime(0, 0);
        if (null !== $lock && $occurredAt->setTime(0, 0) < $lock) {
            throw new FinancePeriodLockedException(sprintf('Период закрыт. Операции с датами ранее %s запрещены.', $lock->format('d.m.Y')));
        }
    }
}

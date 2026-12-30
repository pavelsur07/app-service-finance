<?php

declare(strict_types=1);

namespace App\Cash\Exception;

use App\Cash\Entity\Transfer\CashTransfer;
use App\Shared\Domain\Exception\UserFacingException;

/** Перевод с этим ключом повтора уже записан, а повтор пришёл с другими данными. */
final class CashTransferAlreadySavedException extends \RuntimeException implements CashApiExceptionInterface, UserFacingException
{
    public static function forTransfer(CashTransfer $saved): self
    {
        $source = $saved->getSourceTransaction();
        $target = $saved->getTargetTransaction();

        return new self(sprintf(
            $saved->isDeleted()
                ? 'Перевод уже записан и затем удалён: %s, %s → %s, %s %s. Восстановить его можно в «Удалённых переводах».'
                : 'Перевод уже записан с другими данными: %s, %s → %s, %s %s. Последние правки не сохранены.',
            $source->getOccurredAt()->format('d.m.Y'),
            $source->getMoneyAccount()->getName(),
            $target->getMoneyAccount()->getName(),
            $source->getAmount(),
            $source->getCurrency(),
        ));
    }

    public function httpStatus(): int
    {
        return 409;
    }

    public function errorCode(): string
    {
        return 'cash_transfer_already_saved';
    }

    public function publicMessage(): string
    {
        return $this->getMessage();
    }
}

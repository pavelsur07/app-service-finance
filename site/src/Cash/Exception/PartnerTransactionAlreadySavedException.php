<?php

declare(strict_types=1);

namespace App\Cash\Exception;

use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\Transaction\CashDirection;
use App\Shared\Domain\Exception\UserFacingException;

/** Операция с этим ключом повтора уже записана, а повтор пришёл с другими данными. */
final class PartnerTransactionAlreadySavedException extends \RuntimeException implements CashApiExceptionInterface, UserFacingException
{
    public static function forTransaction(CashTransaction $saved): self
    {
        return new self(sprintf(
            'Операция уже записана с другими данными: %s, %s %s %s. Последние правки не сохранены.',
            $saved->getOccurredAt()->format('d.m.Y'),
            CashDirection::INFLOW === $saved->getDirection() ? 'приход' : 'расход',
            $saved->getAmount(),
            $saved->getCurrency(),
        ));
    }

    public function httpStatus(): int
    {
        return 409;
    }

    public function errorCode(): string
    {
        return 'partner_transaction_already_saved';
    }

    public function publicMessage(): string
    {
        return $this->getMessage();
    }
}

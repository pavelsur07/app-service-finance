<?php

declare(strict_types=1);

namespace App\Cash\Exception;

use App\Cash\Entity\Transaction\CashTransaction;
use App\Shared\Domain\Exception\UserFacingException;

/** Операция с этим ключом повтора уже записана, а повтор пришёл с другими данными. */
final class PartnerTransactionAlreadySavedException extends \RuntimeException implements CashApiExceptionInterface, UserFacingException
{
    public static function forTransaction(CashTransaction $saved): self
    {
        return new self(CashTransactionAlreadySavedException::describe($saved));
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

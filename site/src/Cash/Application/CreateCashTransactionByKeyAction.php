<?php

declare(strict_types=1);

namespace App\Cash\Application;

use App\Cash\Application\DTO\CashTransactionDTO;
use App\Cash\Application\Service\Transaction\CashTransactionEntryFingerprint;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Exception\CashTransactionAlreadySavedException;

/**
 * Создание операции из формы по ключу повтора: повтор тех же данных, в том числе одновременный,
 * возвращает записанную операцию, другие данные с тем же ключом — 409. Коммитит AddCashTransactionAction.
 */
final readonly class CreateCashTransactionByKeyAction
{
    private const string FINGERPRINT = 'entry_fingerprint';

    public function __construct(
        private AddCashTransactionAction $add,
        private CashTransactionEntryFingerprint $fingerprints,
    ) {
    }

    public function __invoke(CashTransactionDTO $dto): CashTransaction
    {
        if (null === $dto->idempotencyKey) {
            throw new \LogicException('Создание по ключу требует ключ повтора.');
        }
        $fingerprint = $this->fingerprints->of($dto);
        $dto->rawData = [self::FINGERPRINT => $fingerprint];
        $transaction = ($this->add)($dto);
        // Без отпечатка — операция записана до его появления.
        if ($fingerprint !== ($transaction->getRawData()[self::FINGERPRINT] ?? $fingerprint)) {
            throw CashTransactionAlreadySavedException::forTransaction($transaction);
        }

        return $transaction;
    }
}

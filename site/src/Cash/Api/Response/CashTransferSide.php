<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Entity\Transaction\CashTransaction;
use OpenApi\Attributes as OA;

/** Сторона перевода в списке: счёт и сумма. */
#[OA\Schema(
    schema: 'CashTransferSide',
    required: ['account', 'amount', 'currency'],
    properties: [
        new OA\Property(property: 'account', type: 'string'),
        new OA\Property(property: 'amount', description: 'Без знака, decimal-строка', type: 'string', example: '9500.25'),
        new OA\Property(property: 'currency', type: 'string', example: 'RUB'),
    ],
)]
final readonly class CashTransferSide
{
    public function __construct(private CashTransaction $transaction)
    {
    }

    /** @return array{account: string, amount: string, currency: string} */
    public function toArray(): array
    {
        return ['account' => $this->transaction->getMoneyAccount()->getName(), 'amount' => $this->transaction->getAmount(), 'currency' => $this->transaction->getCurrency()];
    }
}

<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Entity\Transaction\CashTransaction;
use OpenApi\Attributes as OA;

/** Сторона перевода: списание или поступление. */
#[OA\Schema(
    schema: 'CashTransferLeg',
    required: ['transaction_id', 'account', 'amount', 'currency', 'category'],
    properties: [
        new OA\Property(property: 'transaction_id', description: 'Операция ДДС', type: 'string', format: 'uuid'),
        new OA\Property(property: 'account', required: ['id', 'name'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'name', type: 'string'),
        ], type: 'object'),
        new OA\Property(property: 'amount', description: 'Без знака, decimal-строка', type: 'string', example: '9500.25'),
        new OA\Property(property: 'currency', type: 'string', example: 'RUB'),
        new OA\Property(property: 'category', description: 'Техническая статья: группа, статья', type: 'array', items: new OA\Items(type: 'string')),
    ],
)]
final readonly class CashTransferLeg
{
    public function __construct(private CashTransaction $transaction)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $transaction = $this->transaction;
        $category = $transaction->getSingleSplitCategory();

        return [
            'transaction_id' => (string) $transaction->getId(),
            'account' => ['id' => (string) $transaction->getMoneyAccount()->getId(), 'name' => $transaction->getMoneyAccount()->getName()],
            'amount' => $transaction->getAmount(),
            'currency' => $transaction->getCurrency(),
            'category' => array_values(array_filter([$category?->getParent()?->getName(), $category?->getName()])),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Entity\Accounts\MoneyAccount;
use OpenApi\Attributes as OA;

/** Счета формы перевода — те же, что принимает CashTransferType. */
#[OA\Schema(
    schema: 'CashTransferFormResponse',
    required: ['default_date', 'accounts'],
    properties: [
        new OA\Property(property: 'default_date', type: 'string', format: 'date'),
        new OA\Property(property: 'accounts', description: 'Активные счета, кроме криптокошельков', type: 'array', items: new OA\Items(required: ['id', 'name', 'currency', 'balance'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'balance', type: 'string'),
            new OA\Property(property: 'currency', type: 'string', example: 'RUB'),
        ], type: 'object')),
    ],
)]
final readonly class CashTransferFormResponse
{
    /**
     * @param list<MoneyAccount> $accounts
     * @param array<int|string,string> $balances
     */
    public function __construct(private \DateTimeImmutable $defaultDate, private array $accounts, private array $balances)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'default_date' => $this->defaultDate->format('Y-m-d'),
            'accounts' => array_map(fn (MoneyAccount $account): array => ['id' => (string) $account->getId(), 'name' => $account->getName(), 'currency' => $account->getCurrency(), 'balance' => $this->balances[(string) $account->getId()] ?? '0.00'], $this->accounts),
        ];
    }
}

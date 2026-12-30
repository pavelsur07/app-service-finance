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
        new OA\Property(property: 'accounts', description: 'Активные счета, кроме криптокошельков', type: 'array', items: new OA\Items(required: ['id', 'name', 'currency'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'currency', type: 'string', example: 'RUB'),
        ], type: 'object')),
    ],
)]
final readonly class CashTransferFormResponse
{
    /** @param list<MoneyAccount> $accounts */
    public function __construct(private \DateTimeImmutable $defaultDate, private array $accounts)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'default_date' => $this->defaultDate->format('Y-m-d'),
            'accounts' => array_map(static fn (MoneyAccount $account): array => ['id' => (string) $account->getId(), 'name' => $account->getName(), 'currency' => $account->getCurrency()], $this->accounts),
        ];
    }
}

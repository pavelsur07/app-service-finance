<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Entity\Accounts\MoneyAccount;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['today', 'accounts', 'totals'], properties: [
    new OA\Property(property: 'today', type: 'string', format: 'date'),
    new OA\Property(property: 'totals', type: 'object', additionalProperties: new OA\AdditionalProperties(type: 'string')),
    new OA\Property(property: 'accounts', type: 'array', items: new OA\Items(type: 'object', required: ['id', 'type', 'name', 'currency', 'opening_balance', 'opening_balance_date', 'minimum_safe_balance', 'balance', 'is_default', 'closed', 'can_change_currency', 'bank_connected', 'below_minimum', 'bank_name', 'account_number', 'iban', 'bic', 'corr_account', 'location', 'responsible_person', 'provider', 'wallet_id'], properties: [
        new OA\Property(property: 'id', type: 'string'),
        new OA\Property(property: 'type', type: 'string'),
        new OA\Property(property: 'name', type: 'string'),
        new OA\Property(property: 'currency', type: 'string'),
        new OA\Property(property: 'opening_balance', type: 'string'),
        new OA\Property(property: 'opening_balance_date', type: 'string'),
        new OA\Property(property: 'minimum_safe_balance', type: 'string'),
        new OA\Property(property: 'balance', type: 'string'),
        new OA\Property(property: 'is_default', type: 'boolean'),
        new OA\Property(property: 'closed', type: 'boolean'),
        new OA\Property(property: 'can_change_currency', type: 'boolean'),
        new OA\Property(property: 'bank_connected', type: 'boolean'),
        new OA\Property(property: 'below_minimum', type: 'boolean'),
        new OA\Property(property: 'bank_name', type: 'string', nullable: true),
        new OA\Property(property: 'account_number', type: 'string', nullable: true),
        new OA\Property(property: 'iban', type: 'string', nullable: true),
        new OA\Property(property: 'bic', type: 'string', nullable: true),
        new OA\Property(property: 'corr_account', type: 'string', nullable: true),
        new OA\Property(property: 'location', type: 'string', nullable: true),
        new OA\Property(property: 'responsible_person', type: 'string', nullable: true),
        new OA\Property(property: 'provider', type: 'string', nullable: true),
        new OA\Property(property: 'wallet_id', type: 'string', nullable: true),
    ])),
])]
final readonly class MoneyAccountsResponse
{
    /** @param list<MoneyAccount> $accounts
     * @param array<int|string,string> $balances
     */
    public function __construct(private string $today, private array $accounts, private array $balances, private string $q, private bool $closed)
    {
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        $rows = $totals = [];
        foreach ($this->accounts as $account) {
            $balance = $this->balances[(string) $account->getId()] ?? '0.00';
            $currency = $account->getCurrency();
            if ($account->isActive() !== $this->closed && ('' === $this->q || false !== mb_stripos(implode(' ', [$account->getName(), $account->getAccountNumber(), $account->getBankName()]), $this->q))) {
                $totals[$currency] = bcadd($totals[$currency] ?? '0', $balance, 2);
            }
            $min = $account->getMinimumSafeBalance();
            $rows[] = [
                'id' => $account->getId(), 'name' => $account->getName(), 'type' => $account->getType()->value, 'currency' => $currency,
                'opening_balance' => $account->getOpeningBalance(), 'opening_balance_date' => $account->getOpeningBalanceDate()->format('Y-m-d'),
                'minimum_safe_balance' => $min, 'balance' => $balance, 'below_minimum' => bccomp($min, '0', 2) > 0 && bccomp($balance, $min, 2) < 0,
                'is_default' => $account->isDefault(), 'closed' => !$account->isActive(), 'can_change_currency' => false,
                'bank_connected' => null !== $account->getBankApiSource(),
                'bank_name' => $account->getBankName(),
                'account_number' => $account->getAccountNumber(),
                'iban' => $account->getIban(),
                'bic' => $account->getBic(),
                'corr_account' => $account->getCorrAccount(),
                'location' => $account->getLocation(),
                'responsible_person' => $account->getResponsiblePerson(),
                'provider' => $account->getProvider(),
                'wallet_id' => $account->getWalletId(),
            ];
        }

        return ['today' => $this->today, 'accounts' => $rows, 'totals' => (object) $totals];
    }
}

<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType as OperationType;

final readonly class CashRuleLearningOperation
{
    /** @param array<string, mixed> $row */
    public function __construct(array $row)
    {
        $this->id = (string) $row['id'];
        $this->date = (string) $row['occurred_at'];
        $this->categoryId = (string) $row['cashflow_category_id'];
        $this->category = (string) $row['category_name'];
        $this->categoryAssignable = (bool) $row['category_assignable'];
        $this->direction = OperationType::from((string) $row['direction']);
        $this->party = (string) $row['party'];
        $this->partyName = (string) $row['counterparty_name'];
        $this->account = (string) $row['money_account_id'];
        $this->accountName = (string) $row['money_account_name'];
        $this->description = (string) $row['description'];
        $this->amount = (string) $row['amount'];
        $this->currency = (string) $row['currency'];
        $this->documentType = mb_strtolower(trim((string) $row['doc_type']), 'UTF-8');
        $this->merchant = (string) $row['merchant'];
    }

    public string $id;
    public string $date;
    public string $categoryId;
    public string $category;
    public bool $categoryAssignable;
    public OperationType $direction;
    public string $party;
    public string $partyName;
    public string $account;
    public string $accountName;
    public string $description;
    public string $amount;
    public string $currency;
    public string $documentType;
    public string $merchant;
}

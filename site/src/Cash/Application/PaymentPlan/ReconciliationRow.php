<?php

declare(strict_types=1);

namespace App\Cash\Application\PaymentPlan;

final readonly class ReconciliationRow
{
    public string $key;

    public function __construct(
        public string $plan,
        public string $date,
        public string $amount,
        public string $currency,
        public string $direction,
        public string $article,
        public ?string $party,
        public ?string $account,
        public ?string $comment,
        public ?string $transaction,
        public ?string $paid,
        public ?string $actual,
        public ?string $actualArticle,
        public ?string $actualParty,
        public ?string $actualAccount,
        public string $kind,
        string $revision,
    ) {
        $this->key = hash('sha256', json_encode(\func_get_args(), \JSON_THROW_ON_ERROR));
    }
}

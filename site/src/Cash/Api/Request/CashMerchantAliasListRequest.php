<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

/** Привязки продавцов (GET /api/cash/auto-rules/merchant-aliases). */
final readonly class CashMerchantAliasListRequest
{
    public function __construct(
        public ?string $page = null,
        /** UUID операции: её название продавца подставляется в форму привязки; чужая или нет — 404. */
        public ?string $transaction = null,
    ) {
    }
}

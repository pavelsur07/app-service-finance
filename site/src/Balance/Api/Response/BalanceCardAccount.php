<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Счёт карточки: у счёта — он сам, у статьи — все её счета, включая вложенные статьи. */
#[OA\Schema(required: ['id', 'name', 'archived', 'amounts'])]
final readonly class BalanceCardAccount
{
    public function __construct(public string $id, public string $name, public bool $archived, public BalanceTurnover $amounts)
    {
    }
}

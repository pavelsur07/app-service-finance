<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Строка «Движений»: видимая группа статей или счёт учёта. */
#[OA\Schema(required: ['id', 'kind', 'parentId', 'name', 'type', 'articleName', 'archived', 'amounts'])]
final readonly class BalanceMovementsRow
{
    /**
     * @param string|null $parentId ближайшая видимая группа
     * @param string|null $articleName статья счёта; у группы — null
     * @param BalanceTurnover $amounts у группы — сумма всех её счетов
     */
    public function __construct(
        public string $id,
        #[OA\Property(type: 'string', enum: ['group', 'account'])]
        public string $kind,
        public ?string $parentId,
        public string $name,
        #[OA\Property(type: 'string', enum: ['asset', 'passive'])]
        public string $type,
        public ?string $articleName,
        public bool $archived,
        public BalanceTurnover $amounts,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Операция в группе «Разбора». */
#[OA\Schema(required: ['id', 'date', 'amount', 'account', 'description', 'closed'])]
final readonly class BalanceCashGroupOperation
{
    /**
     * @param string $amount часть операции, попавшая в группу, в минимальных единицах
     * @param bool $closed операция в закрытом месяце
     */
    public function __construct(
        public string $id,
        #[OA\Property(type: 'string', format: 'date')]
        public string $date,
        public string $amount,
        public string $account,
        public string $description,
        public bool $closed,
    ) {
    }
}

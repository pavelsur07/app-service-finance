<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Строка отчёта «Баланс»: видимая статья вместе с вложенными. */
#[OA\Schema(required: ['id', 'parentId', 'name', 'type', 'amount', 'compareAmount'])]
final readonly class BalanceReportRow
{
    /**
     * @param string|null $parentId ближайшая видимая группа
     * @param string $amount остаток на дату, минимальные единицы валюты книги
     * @param string|null $compareAmount остаток на дату сравнения; null — сравнивать не с чем
     */
    public function __construct(
        public string $id,
        public ?string $parentId,
        public string $name,
        #[OA\Property(type: 'string', enum: ['asset', 'passive'])]
        public string $type,
        public string $amount,
        public ?string $compareAmount,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['items'])]
final readonly class CashflowCategoryList
{
    /**
     * @param list<CashflowCategoryListItem> $items дерево в порядке обхода: родитель перед вложенными
     */
    public function __construct(public array $items)
    {
    }
}

<?php

declare(strict_types=1);

namespace App\Finance\Api\Response;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['items'])]
final readonly class PLCategoryList
{
    /**
     * @param list<PLCategoryListItem> $items дерево в порядке обхода: родитель перед вложенными
     */
    public function __construct(public array $items)
    {
    }
}

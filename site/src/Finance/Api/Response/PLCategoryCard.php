<?php

declare(strict_types=1);

namespace App\Finance\Api\Response;

use App\Finance\Enum\PLCategoryType;
use App\Finance\Enum\PLExpenseType;
use App\Finance\Enum\PLFlow;
use App\Finance\Enum\PLValueFormat;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['id', 'name', 'code', 'parentId', 'sortOrder', 'type', 'flow', 'expenseType', 'format', 'weightInParent', 'formula', 'calcOrder', 'blockedReason', 'exitLinks', 'usedInFormulas', 'form'])]
final readonly class PLCategoryCard
{
    /**
     * @param string|null $blockedReason почему статью нельзя удалить; null — можно
     * @param list<PLCategoryExitLink> $exitLinks
     * @param list<string> $usedInFormulas названия статей, в формулах которых есть код этой
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?string $code,
        public ?string $parentId,
        public int $sortOrder,
        public PLCategoryType $type,
        public PLFlow $flow,
        public PLExpenseType $expenseType,
        public PLValueFormat $format,
        public string $weightInParent,
        public ?string $formula,
        public ?int $calcOrder,
        public ?string $blockedReason,
        public array $exitLinks,
        public array $usedInFormulas,
        public PLCategoryFormOptions $form,
    ) {
    }
}

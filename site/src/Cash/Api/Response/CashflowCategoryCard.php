<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Enum\Transaction\CashflowFlowKind;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['id', 'name', 'code', 'description', 'status', 'flowKind', 'sort', 'parentId', 'parentName', 'allowPlDocument', 'plCategoryId', 'system', 'parentLocked', 'blockedReason', 'transactions', 'form'])]
final readonly class CashflowCategoryCard
{
    /**
     * @param bool $system открыты только описание, статус и связь с ОПиУ
     * @param bool $parentLocked родителя и вид деятельности изменить нельзя
     * @param string|null $blockedReason почему статью нельзя удалить; null — можно
     * @param int $transactions неудалённые операции со статьёй
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?string $code,
        public ?string $description,
        #[OA\Property(type: 'string', enum: ['active', 'disabled'])]
        public string $status,
        public CashflowFlowKind $flowKind,
        public int $sort,
        public ?string $parentId,
        public ?string $parentName,
        public bool $allowPlDocument,
        public ?string $plCategoryId,
        public bool $system,
        public bool $parentLocked,
        public ?string $blockedReason,
        public int $transactions,
        public CashflowCategoryFormOptions $form,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Enum\Transaction\CashflowFlowKind;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['id', 'parentId', 'name', 'flow', 'flowKind', 'code', 'system', 'disabled', 'allowPlDocument', 'plCategoryName', 'canHaveChildren', 'canMoveUp', 'canMoveDown', 'transactions', 'deletedTransactions', 'links', 'blockedReason'])]
final readonly class CashflowCategoryListItem
{
    /**
     * @param 'in'|'out'|'both' $flow направление статьи или ближайшего предка, у которого оно задано
     * @param string|null $plCategoryName статья ОПиУ по умолчанию
     * @param bool $canMoveUp соседняя статья выше есть, и обе не системные (нехватка номеров между системными не учтена)
     * @param int $transactions неудалённые операции
     * @param int $deletedTransactions удалённые операции: в отчётах их нет, но удалить статью они не дают
     * @param int $links платежи календаря и правила автокатегоризации
     * @param string|null $blockedReason почему статью нельзя удалить; null — можно
     */
    public function __construct(
        public string $id,
        public ?string $parentId,
        public string $name,
        #[OA\Property(type: 'string', enum: ['in', 'out', 'both'])]
        public string $flow,
        public CashflowFlowKind $flowKind,
        public ?string $code,
        public bool $system,
        public bool $disabled,
        public bool $allowPlDocument,
        public ?string $plCategoryName,
        public bool $canHaveChildren,
        public bool $canMoveUp,
        public bool $canMoveDown,
        public int $transactions,
        public int $deletedTransactions,
        public int $links,
        public ?string $blockedReason,
    ) {
    }
}

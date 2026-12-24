<?php

declare(strict_types=1);

namespace App\Finance\Api\Response;

use App\Finance\Enum\PLCategoryType;
use App\Finance\Enum\PLFlow;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['id', 'parentId', 'name', 'type', 'flow', 'code', 'formula', 'unknownCodes', 'subtracted', 'canHaveChildren', 'documentOperations', 'links', 'blockedReason', 'exitLinks', 'usedInFormulas'])]
final readonly class PLCategoryListItem
{
    /**
     * @param string|null $formula только у итогов и показателей: у статьи ввода отчёт её не считает
     * @param list<string> $unknownCodes коды формулы, которых нет у компании
     * @param bool $subtracted сумма вычитается из итога родителя
     * @param int $documentOperations операции неудалённых документов
     * @param int $links статьи ДДС, кредиты и правила маркетплейсов
     * @param string|null $blockedReason почему статью нельзя удалить; null — можно
     * @param list<PLCategoryExitLink> $exitLinks
     * @param list<string> $usedInFormulas названия статей, в формулах которых есть код этой
     */
    public function __construct(
        public string $id,
        public ?string $parentId,
        public string $name,
        public PLCategoryType $type,
        public PLFlow $flow,
        public ?string $code,
        public ?string $formula,
        public array $unknownCodes,
        public bool $subtracted,
        public bool $canHaveChildren,
        public int $documentOperations,
        public int $links,
        public ?string $blockedReason,
        public array $exitLinks,
        public array $usedInFormulas,
    ) {
    }
}

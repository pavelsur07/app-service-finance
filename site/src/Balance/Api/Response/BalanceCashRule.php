<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Строка вкладки «Правила». */
#[OA\Schema(required: ['key', 'section', 'parent', 'name', 'accountId', 'origin', 'operations', 'unavailable', 'options', 'hint', 'suggested', 'marketplaces', 'create'])]
final readonly class BalanceCashRule
{
    /**
     * @param string $key `money:…`, `category:…` или `party:…`
     * @param string|null $parent статья, для которой это исключение
     * @param int $operations операций, для которых действует правило или которые его ждут
     * @param string|null $unavailable что стало недоступно
     * @param list<string> $options счета из шаблона
     * @param bool $marketplaces в шаблоне есть счета площадок: для них нужны исключения
     * @param bool $create можно создать отдельный счёт
     */
    public function __construct(
        public string $key,
        #[OA\Property(type: 'string', enum: ['money', 'in', 'out'])]
        public string $section,
        public ?string $parent,
        public string $name,
        public ?string $accountId,
        #[OA\Property(type: 'string', enum: ['preset', 'manual', 'none'])]
        public string $origin,
        public int $operations,
        #[OA\Property(type: 'string', enum: ['account', 'category', 'party', 'money'], nullable: true)]
        public ?string $unavailable,
        #[OA\Property(type: 'array', items: new OA\Items(type: 'string'))]
        public array $options,
        public bool $hint,
        public ?string $suggested,
        public bool $marketplaces,
        public bool $create,
    ) {
    }
}

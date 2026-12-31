<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Часть операции: статья и её счёт. */
#[OA\Schema(required: ['categoryId', 'category', 'amount', 'accountId', 'level', 'broken', 'suggested', 'options', 'hint'])]
final readonly class BalanceCashPart
{
    /**
     * @param string|null $level на каком уровне назначен счёт
     * @param bool $broken назначенный счёт недоступен
     * @param list<string> $options
     */
    public function __construct(
        public ?string $categoryId,
        public ?string $category,
        public string $amount,
        public ?string $accountId,
        #[OA\Property(type: 'string', enum: ['operation', 'party', 'category'], nullable: true)]
        public ?string $level,
        public bool $broken,
        public ?string $suggested,
        #[OA\Property(type: 'array', items: new OA\Items(type: 'string'))]
        public array $options,
        public bool $hint,
    ) {
    }
}

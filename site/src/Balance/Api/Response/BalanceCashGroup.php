<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** Операции без счёта с общими направлением, статьёй и контрагентом. */
#[OA\Schema(required: ['id', 'inflow', 'categoryId', 'category', 'partyId', 'party', 'count', 'amount', 'articleCount', 'articleAmount', 'broken', 'suggested', 'options', 'hint', 'operations'])]
final readonly class BalanceCashGroup
{
    /**
     * @param int $articleCount операций без счёта по всей статье и направлению
     * @param string|null $broken уровень недоступного назначения, если он у всех операций один
     * @param string|null $suggested счёт, который разрешено выбрать заранее
     * @param list<string> $options счета из шаблона
     * @param bool $hint шаблон найден по названию статьи
     * @param list<BalanceCashGroupOperation> $operations последние операции
     */
    public function __construct(
        public string $id,
        public bool $inflow,
        public ?string $categoryId,
        public ?string $category,
        public ?string $partyId,
        public ?string $party,
        public int $count,
        public string $amount,
        public int $articleCount,
        public string $articleAmount,
        #[OA\Property(type: 'string', enum: ['operation', 'party', 'category'], nullable: true)]
        public ?string $broken,
        public ?string $suggested,
        #[OA\Property(type: 'array', items: new OA\Items(type: 'string'))]
        public array $options,
        public bool $hint,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceCashGroupOperation::class)))]
        public array $operations,
    ) {
    }
}

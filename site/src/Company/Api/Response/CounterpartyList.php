<?php

declare(strict_types=1);

namespace App\Company\Api\Response;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** Страница справочника контрагентов. */
final readonly class CounterpartyList
{
    /**
     * @param list<CounterpartyRow> $items
     * @param int $total найдено по отбору, на всех страницах
     * @param int $archivedCount из них в архиве
     * @param int $page показанная страница: запрошенная дальше последней заменяется последней
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: CounterpartyRow::class)))]
        public array $items,
        public int $total,
        public int $archivedCount,
        public int $page,
        public int $limit,
    ) {
    }
}

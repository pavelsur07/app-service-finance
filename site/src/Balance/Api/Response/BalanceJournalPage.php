<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** Страница списка «Документы баланса». */
final readonly class BalanceJournalPage
{
    /**
     * @param array{all: int, draft: int, posted: int} $counts вкладки статусов по остальным фильтрам
     * @param int $page показанная страница: за концом списка — последняя
     * @param list<BalanceJournalRow> $items
     */
    public function __construct(
        #[OA\Property(type: 'object', required: ['all', 'draft', 'posted'], properties: [
            new OA\Property(property: 'all', type: 'integer'),
            new OA\Property(property: 'draft', type: 'integer'),
            new OA\Property(property: 'posted', type: 'integer'),
        ])]
        public array $counts,
        public int $total,
        public int $page,
        public int $perPage,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceJournalRow::class)))]
        public array $items,
    ) {
    }
}

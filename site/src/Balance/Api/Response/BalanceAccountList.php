<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** Счета учёта вместе с деревом статей — все сразу, без страниц. */
final readonly class BalanceAccountList
{
    /**
     * @param string                             $today       дата остатков по Москве
     * @param int                                $digits      знаков после запятой у валюты
     * @param array{manage: bool, prepare: bool} $permissions
     * @param list<BalanceArticleRow>            $articles    в порядке «Статей баланса»
     * @param list<BalanceAccountRow>            $accounts
     */
    public function __construct(
        #[OA\Property(type: 'string', format: 'date')]
        public string $today,
        public string $currency,
        public int $digits,
        #[OA\Property(type: 'object', required: ['manage', 'prepare'], properties: [
            new OA\Property(property: 'manage', type: 'boolean'),
            new OA\Property(property: 'prepare', type: 'boolean'),
        ])]
        public array $permissions,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceArticleRow::class)))]
        public array $articles,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceAccountRow::class)))]
        public array $accounts,
    ) {
    }
}

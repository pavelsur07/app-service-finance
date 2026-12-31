<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** Карточка счёта или статьи: остатки, обороты и движения за период. */
#[OA\Schema(required: ['today', 'from', 'to', 'effectiveFrom', 'currency', 'digits', 'initialized', 'startDate', 'started', 'canManage', 'amounts', 'accounts', 'moves', 'counts', 'total', 'found', 'page', 'perPage', 'rows'])]
final readonly class BalanceCardView
{
    /**
     * @param string $today сегодня по Москве
     * @param string|null $effectiveFrom фактическое начало: не раньше начала учёта; null — период раньше учёта
     * @param BalanceTurnover $amounts за весь период, от отбора не зависит
     * @param list<BalanceCardAccount> $accounts в порядке «Статей баланса»
     * @param int $moves движений за период без отбора
     * @param array{all: int, increase: int, decrease: int} $counts по всем фильтрам, кроме `direction`
     * @param int $total движений в отборе
     * @param string $found увеличения минус уменьшения отбора по всем страницам
     * @param list<BalanceCardMove> $rows сверху свежие
     */
    public function __construct(
        #[OA\Property(type: 'string', format: 'date')]
        public string $today,
        #[OA\Property(type: 'string', format: 'date')]
        public string $from,
        #[OA\Property(type: 'string', format: 'date')]
        public string $to,
        #[OA\Property(type: 'string', format: 'date', nullable: true)]
        public ?string $effectiveFrom,
        public ?string $currency,
        public int $digits,
        public bool $initialized,
        #[OA\Property(type: 'string', format: 'date', nullable: true)]
        public ?string $startDate,
        public bool $started,
        public bool $canManage,
        public BalanceTurnover $amounts,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceCardAccount::class)))]
        public array $accounts,
        public int $moves,
        #[OA\Property(type: 'object', required: ['all', 'increase', 'decrease'], properties: [
            new OA\Property(property: 'all', type: 'integer'),
            new OA\Property(property: 'increase', type: 'integer'),
            new OA\Property(property: 'decrease', type: 'integer'),
        ])]
        public array $counts,
        public int $total,
        public string $found,
        public int $page,
        public int $perPage,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceCardMove::class)))]
        public array $rows,
    ) {
    }
}

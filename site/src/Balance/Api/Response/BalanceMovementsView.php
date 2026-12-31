<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** «Движения»: остатки и обороты всех счетов за период. */
#[OA\Schema(required: ['today', 'from', 'to', 'effectiveFrom', 'currency', 'digits', 'initialized', 'startDate', 'started', 'canManage', 'asset', 'passive', 'difference', 'drafts', 'rows'])]
final readonly class BalanceMovementsView
{
    /**
     * @param string $today сегодня по Москве
     * @param string|null $effectiveFrom фактическое начало: не раньше начала учёта; null — период раньше учёта
     * @param string|null $currency null — валюта книги не выбрана
     * @param int $digits знаков после запятой у валюты
     * @param bool $initialized учёт начат: проведены начальные остатки
     * @param bool $started к концу периода учёт уже вёлся; иначе строк нет
     * @param string $difference актив минус пассив на конец
     * @param int $drafts черновиков с датой не позже конца периода
     * @param list<BalanceMovementsRow> $rows в порядке «Статей баланса»: группа, затем её счета и подгруппы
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
        public BalanceTurnover $asset,
        public BalanceTurnover $passive,
        public string $difference,
        public int $drafts,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceMovementsRow::class)))]
        public array $rows,
    ) {
    }
}

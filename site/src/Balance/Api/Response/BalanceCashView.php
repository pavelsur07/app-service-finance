<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** Экран «Проводки ДДС»: состояние и вкладка «Разбор». */
#[OA\Schema(required: ['state', 'operations', 'groupsTotal', 'groups', 'unlinked', 'failed', 'accounts'])]
final readonly class BalanceCashView
{
    /**
     * @param int $operations операций без счёта
     * @param list<BalanceCashGroup> $groups
     * @param list<BalanceCashUnlinked> $unlinked
     * @param int $failed операций, которые не провелись по другим причинам
     * @param list<BalanceCashAccount> $accounts
     */
    public function __construct(
        public BalanceCashState $state,
        public int $operations,
        public int $groupsTotal,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceCashGroup::class)))]
        public array $groups,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceCashUnlinked::class)))]
        public array $unlinked,
        public int $failed,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceCashAccount::class)))]
        public array $accounts,
    ) {
    }
}

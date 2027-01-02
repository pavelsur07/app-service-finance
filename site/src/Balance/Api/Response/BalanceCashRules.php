<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** Вкладка «Правила». */
#[OA\Schema(required: ['revision', 'profile', 'single', 'rows', 'accounts', 'parties'])]
final readonly class BalanceCashRules
{
    /**
     * @param string $profile профиль бизнеса, по которому подобран шаблон
     * @param int $single операций с отдельным назначением
     * @param list<BalanceCashRule> $rows
     * @param list<BalanceCashAccount> $accounts
     * @param list<BalanceCashPartyOffer> $parties исключения, которые предлагает шаблон
     */
    public function __construct(
        public int $revision,
        public string $profile,
        public int $single,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceCashRule::class)))]
        public array $rows,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceCashAccount::class)))]
        public array $accounts,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceCashPartyOffer::class)))]
        public array $parties,
    ) {
    }
}

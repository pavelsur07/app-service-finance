<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** Вкладка «Начисления»: состояние и правила. */
#[OA\Schema(required: ['revision', 'enabled', 'mine', 'from', 'start', 'bookStart', 'blocked', 'rules', 'accounts'])]
final readonly class BalanceAccrualView
{
    /**
     * @param bool $enabled документы ОПиУ проводятся сами
     * @param bool $mine автопроведение включил текущий пользователь
     * @param string|null $from дата, с которой начисляются документы
     * @param string|null $start прежняя дата начала: с неё можно возобновить
     * @param string|null $blocked почему начисления нельзя включить
     * @param list<BalanceAccrualRule> $rules
     * @param list<BalanceCashAccount> $accounts счета расчётов
     */
    public function __construct(
        public int $revision,
        public bool $enabled,
        public bool $mine,
        #[OA\Property(type: 'string', format: 'date', nullable: true)]
        public ?string $from,
        #[OA\Property(type: 'string', format: 'date', nullable: true)]
        public ?string $start,
        #[OA\Property(type: 'string', format: 'date')]
        public string $bookStart,
        public ?string $blocked,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceAccrualRule::class)))]
        public array $rules,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceCashAccount::class)))]
        public array $accounts,
    ) {
    }
}

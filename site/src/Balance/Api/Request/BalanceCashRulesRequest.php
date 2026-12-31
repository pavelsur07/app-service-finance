<?php

declare(strict_types=1);

namespace App\Balance\Api\Request;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/** Пачка правил: сохраняется целиком или не сохраняется. */
#[OA\Schema(required: ['revision', 'changes'])]
final readonly class BalanceCashRulesRequest
{
    /**
     * @param int $revision версия настроек, которую видел пользователь
     * @param list<BalanceCashRuleChange> $changes
     */
    public function __construct(
        public int $revision,
        #[Assert\Count(min: 1, max: 1000, minMessage: 'Изменений нет.')]
        #[Assert\Valid]
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceCashRuleChange::class)))]
        public array $changes,
    ) {
    }

    /** @return array<string, string> правила в виде `CashPostingSettings::save()`: пустая строка — убрать */
    public function map(): array
    {
        return BalanceCashRuleChange::map($this->changes);
    }
}

<?php

declare(strict_types=1);

namespace App\Balance\Api\Request;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/** Применение шаблона после предпросмотра. */
#[OA\Schema(required: ['revision', 'changes', 'digest'])]
final readonly class BalanceCashPresetApplyRequest
{
    /**
     * @param int $revision версия настроек, которую видел пользователь
     * @param list<BalanceCashRuleChange> $changes
     * @param string $digest из предпросмотра
     * @param list<string> $allowNegative счета из `negative` предпросмотра, которым разрешён отрицательный остаток
     */
    public function __construct(
        public int $revision,
        #[Assert\Count(min: 1, max: 1000, minMessage: 'Изменений нет.')]
        #[Assert\Valid]
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BalanceCashRuleChange::class)))]
        public array $changes,
        #[Assert\NotBlank(message: 'Повторите расчёт.')]
        public string $digest,
        #[Assert\Unique(message: 'Счёт указан дважды.')]
        #[Assert\All([new Assert\Uuid(message: 'Проверьте счёт.')])]
        #[OA\Property(type: 'array', items: new OA\Items(type: 'string', format: 'uuid'))]
        public array $allowNegative = [],
    ) {
    }

    /** @return array<string, string> правила в виде `CashPostingSettings::save()`: пустая строка — убрать */
    public function map(): array
    {
        return BalanceCashRuleChange::map($this->changes);
    }
}

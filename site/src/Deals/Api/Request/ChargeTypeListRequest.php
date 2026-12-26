<?php

declare(strict_types=1);

namespace App\Deals\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Фильтр и страница типов расходов (GET /api/deals/charge-types). Имена — как в адресе страницы
 * `/deals/charge-types`, пустая строка — «без фильтра».
 */
final readonly class ChargeTypeListRequest
{
    public function __construct(
        #[Assert\Choice(choices: ['1', '0', ''])]
        public ?string $isActive = null,
        // Верхняя граница — чтобы смещение (page - 1) * limit не вышло за int.
        #[Assert\Range(min: 1, max: 1_000_000)]
        public int $page = 1,
        #[Assert\Range(min: 1, max: 200)]
        public int $limit = 20,
        #[Assert\Choice(['goods', 'material', 'service'])]
        public ?string $kind = null,
        #[Assert\Length(max: 255)] public string $q = '',
    ) {
    }

    public function active(): ?bool
    {
        return null === $this->isActive || '' === $this->isActive ? null : '1' === $this->isActive;
    }
}

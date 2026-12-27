<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Api\Request;

use App\MarketplaceSalesPlan\Application\DTO\SalesPlanPageFilter;
use App\MarketplaceSalesPlan\Exception\ActiveCompanyChangedException;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Параметры вкладки «План»: список, xlsx и панель товара (ей нужен только месяц). Имена — как в адресе страницы
 * `/marketplace/sales-plan/plan`; значения проверяет {@see SalesPlanPageFilter::fromQuery()}.
 */
final readonly class PlanRequest
{
    /**
     * @param list<string> $tags
     */
    public function __construct(
        public string $month = '',
        public string $channel = '',
        public string $q = '',
        public array $tags = [],
        #[Assert\Positive]
        public int $page = 1,
        #[Assert\Range(min: 1, max: 200)]
        public int $limit = 50,
        /** Компания, для которой открыта страница; пусто — не сверять. */
        #[Assert\Uuid(strict: false)]
        public string $company = '',
    ) {
    }

    /** Активную компанию сменили в другой вкладке — 409, а не данные другой компании под прежней шапкой. */
    public function assertCompany(string $activeCompanyId): void
    {
        if ('' !== $this->company && $this->company !== $activeCompanyId) {
            throw new ActiveCompanyChangedException();
        }
    }

    public function filter(\DateTimeImmutable $today): SalesPlanPageFilter
    {
        return SalesPlanPageFilter::fromQuery(get_object_vars($this), $today);
    }
}

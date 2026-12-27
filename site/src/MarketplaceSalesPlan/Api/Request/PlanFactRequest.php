<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Api\Request;

use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFactFilter;
use App\MarketplaceSalesPlan\Exception\ActiveCompanyChangedException;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Параметры вкладки «РнП»: отчёт, его xlsx и варианты фильтра «SKU». Имена — как в адресе страницы
 * `/marketplace/sales-plan`: остров держит состояние в адресе. Пустая строка — «без фильтра»; значения
 * проверяет {@see SalesPlanFactFilter::fromQuery()}.
 */
final readonly class PlanFactRequest
{
    /**
     * @param list<string> $tags
     * @param list<string> $skus `канал:SKU маркетплейса`
     */
    public function __construct(
        public string $from = '',
        public string $to = '',
        public string $step = '',
        public string $view = '',
        public string $channel = '',
        public string $q = '',
        public array $tags = [],
        public array $skus = [],
        public string $sort = '',
        public string $dir = '',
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

    public function filter(\DateTimeImmutable $today): SalesPlanFactFilter
    {
        return SalesPlanFactFilter::fromQuery(get_object_vars($this), $today);
    }
}

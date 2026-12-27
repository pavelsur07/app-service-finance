<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Api\Request;

use App\MarketplaceSalesPlan\Application\DTO\FillSalesPlanMonthCommand;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanPageFilter;
use App\MarketplaceSalesPlan\Application\FillSalesPlanMonthAction;
use App\MarketplaceSalesPlan\Domain\RubleAmount;
use App\MarketplaceSalesPlan\Domain\SalesPlanCell;
use App\MarketplaceSalesPlan\Exception\ActiveCompanyChangedException;
use App\MarketplaceSalesPlan\Exception\InvalidSalesPlanException;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * «Заполнить месяц»: отмеченные листинги (`listing_ids`) или все листинги фильтра (`all`) получают одинаковые
 * продажи за месяц, чек и себестоимость единицы. Числа — текстом, как ввёл человек: «1 000,50».
 */
final readonly class FillSalesPlanRequest
{
    /**
     * @param list<string> $listing_ids
     * @param list<string> $tags
     */
    public function __construct(
        #[Assert\NotBlank]
        public string $month = '',
        #[OA\Property(description: 'Продажи за месяц на листинг, шт; 0 — убрать из плана месяца')]
        public string $qty = '',
        #[OA\Property(description: 'Средний чек до СПП, ₽')]
        public string $check = '',
        #[OA\Property(description: 'Себестоимость единицы, ₽; пусто — цена листинга на 1-е число месяца')]
        public string $cost = '',
        #[OA\Property(description: 'Все листинги под channel, q и tags вместо listing_ids')]
        public bool $all = false,
        #[Assert\Count(max: FillSalesPlanMonthAction::MAX_LISTINGS)]
        #[Assert\All([new Assert\NotBlank(), new Assert\Type('string')])]
        public array $listing_ids = [],
        public string $channel = '',
        public string $q = '',
        #[Assert\All([new Assert\Type('string')])]
        public array $tags = [],
        /** Компания, для которой открыта страница; пусто — не сверять. */
        #[Assert\Uuid(strict: false)]
        public string $company = '',
    ) {
    }

    /** Активную компанию сменили в другой вкладке: «все по фильтру» записало бы план её листингам — 409. */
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

    /**
     * @param list<string> $listingIds отмеченные или все листинги фильтра
     */
    public function command(string $companyId, array $listingIds, SalesPlanPageFilter $filter): FillSalesPlanMonthCommand
    {
        if ([] === $listingIds) {
            throw new InvalidSalesPlanException($this->all ? 'Под фильтр не попал ни один листинг.' : 'Отметьте листинги или выберите «Все листинги по фильтру».');
        }
        $qty = trim($this->qty);
        if (!ctype_digit($qty) || \strlen($qty) > 6 || (int) $qty > SalesPlanCell::MAX_QTY) {
            throw new InvalidSalesPlanException('Продажи за месяц — целое число от 0 до 100 000.');
        }
        $check = RubleAmount::parse($this->check)
            ?? throw new InvalidSalesPlanException('Средний чек — число от 0 до 10 млн ₽, не больше двух знаков после запятой.');
        $cost = '' === trim($this->cost) ? null : (RubleAmount::parse($this->cost)
            ?? throw new InvalidSalesPlanException('Себестоимость — число от 0 до 10 млн ₽ или пусто (цена листинга).'));

        return new FillSalesPlanMonthCommand($companyId, $listingIds, $filter->month, (int) $qty, $check, $cost);
    }
}

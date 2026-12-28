<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Application\DTO;

use App\MarketplaceEconomics\Exception\InvalidEconomicsPeriodException;
use Ramsey\Uuid\Uuid;

final readonly class SkuEconomicsFilter
{
    public const MAX_DAYS = 366;
    /** Колонки отчёта R1 (id колонки на экране): сортировка — по любой из них. */
    public const SORTS = [
        'supplierSku', 'returnsQty', 'returnsAmount', 'stockQty', 'stockValue', 'totalCosts', 'roi',
        'md1PerUnit', 'md2PerUnit', 'fullPerUnit', 'commissionPerUnit', 'advertising', 'advertisingPct', 'subscriptions', 'subscriptionsPct', 'otherPromotion', 'otherPromotionPct',
        'sku', 'title', 'category', 'tags', 'abcRevenue', 'abcProfit',
        'sales', 'revenue', 'revenueWithSpp', 'spp', 'vat', 'revenueNet', 'costPrice', 'costPriceSold', 'costPriceSoldPct', 'costPriceReturns', 'costPriceReturnsPct', 'costPriceSelfBuyout', 'gross',
        'commission', 'commissionPct', 'logisticsTo', 'logisticsToPct', 'logisticsBack', 'logisticsBackPct', 'acquiring', 'acquiringPct', 'otherMd1', 'otherMd1Pct', 'md1', 'md1Pct',
        'ads', 'drr', 'md2', 'md2Pct', 'overhead', 'full', 'fullPct',
        'costPricePerUnit', 'logisticsPerUnit', 'cacPerUnit', 'averageCheck',
        'selfBuyoutQty', 'selfBuyout', 'selfBuyoutPerUnit', 'selfBuyoutShare', 'goodsReturn',
    ];
    /** Колонки листинга: у группы (категория, тег) их нет — группы идут по названию. */
    public const LISTING_SORTS = ['supplierSku', 'sku', 'title', 'category', 'tags', 'abcRevenue', 'abcProfit'];
    /** Каналы канона (`MarketplaceType::value`) и их подписи в отчётах. */
    public const CHANNELS = ['ozon' => 'Ozon', 'wildberries' => 'WB'];
    /** Значение фильтра категории «листинги без категории». */
    public const CATEGORY_NONE = 'none';

    /**
     * @param list<string> $tagIds
     */
    public function __construct(
        public \DateTimeImmutable $from,
        public \DateTimeImmutable $to,
        public ?string $connectionRef = null,
        public array $tagIds = [],
        public string $search = '',
        public string $sort = 'md2',
        public bool $desc = true,
        public ?string $channel = null,
        /** false — «Без разнесения»: без строк разнесения витрины, затраты без SKU остаются в «Нераспределено». */
        public bool $allocated = true,
        /** @var list<string> uuid категорий листинга и/или `none` — без категории; пусто — все. */
        public array $categories = [],
        /** true — строки отчёта сгруппированы по категориям листингов. */
        public bool $byCategory = false,
        /** true — листинг несёт все выбранные теги; false — любой из них. */
        public bool $tagsMatchAll = false,
        /** true — строки отчёта сгруппированы по тегам листингов (листинг в каждой своей группе). */
        public bool $byTag = false,
        /** true — управленческий вид: самовыкупы вынесены из продаж в продвижение; false — как в отчёте МП. */
        public bool $selfBuyouts = true,
    ) {
        if ($byCategory && $byTag) {
            throw new InvalidEconomicsPeriodException('Группировка — по категориям или по тегам.');
        }
        foreach ($categories as $category) {
            if (self::CATEGORY_NONE !== $category && !Uuid::isValid($category)) {
                throw new InvalidEconomicsPeriodException('Неизвестная категория.');
            }
        }
        if (null !== $channel && !isset(self::CHANNELS[$channel])) {
            throw new InvalidEconomicsPeriodException('Неизвестный канал.');
        }
        if ($from > $to) {
            throw new InvalidEconomicsPeriodException('Начало периода позже конца.');
        }
        if ((int) $from->diff($to)->days + 1 > self::MAX_DAYS) {
            throw new InvalidEconomicsPeriodException(sprintf('Период — не больше %d дней.', self::MAX_DAYS));
        }
    }

    public function filtersListings(): bool
    {
        return [] !== $this->tagIds || '' !== $this->search || [] !== $this->categories;
    }
}

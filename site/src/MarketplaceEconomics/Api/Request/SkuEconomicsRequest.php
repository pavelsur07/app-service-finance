<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Api\Request;

use App\MarketplaceEconomics\Application\DTO\SkuEconomicsFilter;
use App\MarketplaceEconomics\Exception\ActiveCompanyChangedException;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Параметры отчёта R1 «Экономика SKU»: `GET /api/marketplace-economics/sku` и `…/sku/export`.
 *
 * Имена — как в адресе страницы `/marketplace/economics`: остров держит состояние в адресе,
 * таблица и xlsx читают один набор. Пустая строка — «без фильтра».
 */
final readonly class SkuEconomicsRequest
{
    /**
     * @param list<string> $tags id тегов листингов
     * @param list<string> $category id категорий листингов и/или `none` — без категории
     */
    public function __construct(
        #[Assert\Date]
        public ?string $from = null,
        #[Assert\Date]
        public ?string $to = null,
        #[Assert\Length(max: 255)]
        public string $connection = '',
        #[Assert\Length(max: 32)]
        public string $channel = '',
        #[Assert\Count(max: 100)]
        #[Assert\All([new Assert\Uuid(strict: false)])]
        public array $tags = [],
        #[Assert\Choice(['any', 'all'])]
        #[SerializedName('tags_mode')]
        public string $tagsMode = 'any',
        #[Assert\Count(max: 100)]
        #[Assert\All([new Assert\Type('string')])]
        public array $category = [],
        #[Assert\Length(max: 255)]
        public string $q = '',
        #[Assert\Choice(['', 'category', 'tag'])]
        public string $group = '',
        /** `0` — без разнесения затрат без товара; иначе — с разнесением. */
        #[Assert\Choice(['0', '1'])]
        public string $alloc = '1',
        /** `0` — как в отчёте маркетплейса (самовыкупы — продажи); иначе — управленческий вид. */
        #[Assert\Choice(['0', '1'])]
        #[SerializedName('self_buyouts')]
        public string $selfBuyouts = '1',
        #[Assert\Choice(choices: SkuEconomicsFilter::SORTS)]
        public string $sort = 'md2',
        #[Assert\Choice(['asc', 'desc'])]
        public string $dir = 'desc',
        #[Assert\Positive]
        public int $page = 1,
        #[Assert\Range(min: 1, max: 200)]
        public int $limit = 50,
        /** Компания, для которой открыта страница; пусто — не сверять. */
        #[Assert\Uuid(strict: false)]
        public string $company = '',
    ) {
    }

    /**
     * Остров шлёт компанию своей страницы. Если активную компанию сменили в другой вкладке, отчёт
     * другой компании под прежней шапкой не отдаётся: 409, остров перезагружает страницу.
     */
    public function assertCompany(string $activeCompanyId): void
    {
        if ('' !== $this->company && $this->company !== $activeCompanyId) {
            throw new ActiveCompanyChangedException();
        }
    }

    /**
     * Период, когда в запросе его нет: последние 30 дней по вчера. Его же страница отдаёт острову,
     * чтобы фильтр показывал тот период, который запрошен.
     *
     * @return array{from: string, to: string} Y-m-d
     */
    public static function defaultPeriod(\DateTimeImmutable $today): array
    {
        return ['from' => $today->modify('-30 days')->format('Y-m-d'), 'to' => $today->modify('-1 day')->format('Y-m-d')];
    }

    /** @param bool $selfBuyoutsAllowed право «Самовыкупы»: без него — только вид «как в отчёте МП» */
    public function filter(\DateTimeImmutable $today, bool $selfBuyoutsAllowed = true): SkuEconomicsFilter
    {
        $default = self::defaultPeriod($today);

        return new SkuEconomicsFilter(
            new \DateTimeImmutable(($this->from ?: $default['from']).' 00:00:00'),
            new \DateTimeImmutable(($this->to ?: $default['to']).' 00:00:00'),
            '' === $this->connection ? null : $this->connection,
            array_values(array_filter($this->tags, static fn (string $id): bool => '' !== $id)),
            trim($this->q),
            $this->sort,
            'asc' !== $this->dir,
            '' === $this->channel ? null : $this->channel,
            '0' !== $this->alloc,
            array_values(array_filter($this->category, static fn (string $id): bool => '' !== $id)),
            'category' === $this->group,
            'all' === $this->tagsMode,
            'tag' === $this->group,
            $selfBuyoutsAllowed && '0' !== $this->selfBuyouts,
        );
    }
}

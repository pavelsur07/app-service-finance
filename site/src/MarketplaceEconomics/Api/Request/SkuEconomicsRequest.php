<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Api\Request;

use App\MarketplaceEconomics\Application\DTO\SkuEconomicsFilter;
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
        #[Assert\Choice(choices: SkuEconomicsFilter::SORTS)]
        public string $sort = 'md2',
        #[Assert\Choice(['asc', 'desc'])]
        public string $dir = 'desc',
        #[Assert\Positive]
        public int $page = 1,
        #[Assert\Range(min: 1, max: 200)]
        public int $limit = 50,
    ) {
    }

    /** Период по умолчанию — последние 30 дней по вчера, как у страницы до острова. */
    public function filter(\DateTimeImmutable $today): SkuEconomicsFilter
    {
        return new SkuEconomicsFilter(
            new \DateTimeImmutable(($this->from ?: $today->modify('-30 days')->format('Y-m-d')).' 00:00:00'),
            new \DateTimeImmutable(($this->to ?: $today->modify('-1 day')->format('Y-m-d')).' 00:00:00'),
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
        );
    }
}

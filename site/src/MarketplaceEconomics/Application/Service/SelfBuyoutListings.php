<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Application\Service;

use App\Marketplace\Facade\MarketplaceFacade;
use App\MarketplaceEconomics\Application\DTO\SelfBuyoutListing;
use App\MarketplaceEconomics\Application\DTO\SkuEconomicsFilter;

/**
 * Активные листинги компании для отметок самовыкупа: поиск для формы и сопоставление артикула из файла.
 * Артикул — SKU маркетплейса или артикул продавца, без учёта регистра; маркетплейс сужает выбор.
 */
final readonly class SelfBuyoutListings
{
    private const CHUNK = 500;

    public function __construct(private MarketplaceFacade $marketplace)
    {
    }

    /**
     * Поиск по SKU, артикулу и названию.
     *
     * @return list<SelfBuyoutListing>
     */
    public function search(string $companyId, string $query, int $limit = 20): array
    {
        $needle = mb_strtolower(trim($query));
        $found = array_values(array_filter($this->active($companyId), static function (SelfBuyoutListing $meta) use ($needle): bool {
            foreach ([$meta->sku, $meta->supplierSku, $meta->title] as $value) {
                if (null !== $value && ('' === $needle || str_contains(mb_strtolower($value), $needle))) {
                    return true;
                }
            }

            return false;
        }));
        usort($found, static fn (SelfBuyoutListing $a, SelfBuyoutListing $b): int => strnatcasecmp((string) ($a->title ?? $a->sku), (string) ($b->title ?? $b->sku)) ?: strcmp($a->id, $b->id));

        return \array_slice($found, 0, $limit);
    }

    /**
     * Сопоставить артикулы файла: ключ — `канал|артикул` в нижнем регистре.
     *
     * @param list<array{article: string, channel: ?string}> $articles
     *
     * @return array<string, SelfBuyoutListing|string> листинг или текст ошибки
     */
    public function resolve(string $companyId, array $articles): array
    {
        $index = [];
        foreach ($this->active($companyId) as $meta) {
            foreach (array_unique(array_filter([$meta->sku, $meta->supplierSku])) as $code) {
                $index[mb_strtolower(trim((string) $code))][$meta->id] = $meta;
            }
        }
        $result = [];
        foreach ($articles as ['article' => $article, 'channel' => $channel]) {
            $key = self::key($article, $channel);
            $matches = array_values(array_filter($index[mb_strtolower(trim($article))] ?? [], static fn (SelfBuyoutListing $m): bool => null === $channel || $m->channel === $channel));
            $result[$key] = match (\count($matches)) {
                1 => $matches[0],
                0 => sprintf('Товар «%s» не найден%s.', $article, null === $channel ? '' : ' на '.(SkuEconomicsFilter::CHANNELS[$channel] ?? $channel)),
                default => sprintf('Артикул «%s» есть у %d товаров — укажите SKU маркетплейса%s.', $article, \count($matches), null === $channel ? ' или маркетплейс' : ''),
            };
        }

        return $result;
    }

    public static function key(string $article, ?string $channel): string
    {
        return ($channel ?? '').'|'.mb_strtolower(trim($article));
    }

    /**
     * Товары компании по id, в том числе неактивные: отметка могла остаться на снятом с продажи.
     *
     * @param array<string> $ids
     *
     * @return array<string, SelfBuyoutListing> по id
     */
    public function byIds(string $companyId, array $ids): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($ids)), self::CHUNK) as $chunk) {
            foreach ($this->marketplace->getListingsMetaByIds($companyId, $chunk) as $meta) {
                $found[$meta->id] = new SelfBuyoutListing($meta->id, $meta->sku, $meta->supplierSku, $meta->title, $meta->marketplace, $meta->size);
            }
        }

        return $found;
    }

    /** @return list<SelfBuyoutListing> активные товары компании */
    public function active(string $companyId): array
    {
        $ids = array_map(static fn ($listing): string => $listing->id, $this->marketplace->getActiveListings($companyId, null));

        return array_values($this->byIds($companyId, $ids));
    }
}

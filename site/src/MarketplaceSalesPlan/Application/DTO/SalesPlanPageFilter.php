<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Application\DTO;

use App\MarketplaceSalesPlan\Exception\InvalidSalesPlanException;

/**
 * Фильтр вкладки «План»: месяц, маркетплейс, поиск по SKU, артикулу и названию, теги (любой из выбранных).
 */
final readonly class SalesPlanPageFilter
{
    public const array CHANNELS = ['ozon' => 'Ozon', 'wildberries' => 'Wildberries'];
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    /**
     * @param list<string> $tagIds
     */
    public function __construct(
        public string $month,
        public ?string $channel = null,
        public string $search = '',
        public array $tagIds = [],
    ) {
    }

    /**
     * @param array<string, mixed> $query
     */
    public static function fromQuery(array $query, \DateTimeImmutable $today): self
    {
        $month = \is_string($query['month'] ?? null) && '' !== $query['month'] ? $query['month'] : $today->format('Y-m');
        if (1 !== preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw new InvalidSalesPlanException('Месяц — в виде ГГГГ-ММ.');
        }
        $channel = \is_string($query['channel'] ?? null) && '' !== $query['channel'] ? $query['channel'] : null;
        if (null !== $channel && !isset(self::CHANNELS[$channel])) {
            throw new InvalidSalesPlanException('Маркетплейс — Ozon или Wildberries.');
        }
        $search = \is_string($query['q'] ?? null) ? mb_substr(trim($query['q']), 0, 100) : '';
        $tags = \is_array($query['tags'] ?? null) ? $query['tags'] : [];
        $tagIds = array_values(array_filter(
            array_map(static fn (mixed $id): string => \is_string($id) ? strtolower($id) : '', $tags),
            static fn (string $id): bool => 1 === preg_match(self::UUID_PATTERN, $id),
        ));

        return new self($month, $channel, $search, $tagIds);
    }

    /**
     * «ноябрь 2026».
     */
    public function monthLabel(): string
    {
        $names = ['январь', 'февраль', 'март', 'апрель', 'май', 'июнь', 'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь'];

        return $names[(int) substr($this->month, 5, 2) - 1].' '.substr($this->month, 0, 4);
    }

    public function firstDay(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->month.'-01');
    }

    public function lastDay(): \DateTimeImmutable
    {
        return $this->firstDay()->modify('last day of this month');
    }

    public function days(): int
    {
        return (int) $this->firstDay()->format('t');
    }

    /**
     * @return array<string, string|list<string>> параметры ссылки без пустых значений
     */
    public function toQuery(): array
    {
        return array_filter(
            ['month' => $this->month, 'channel' => $this->channel ?? '', 'q' => $this->search, 'tags' => $this->tagIds],
            static fn (string|array $value): bool => '' !== $value && [] !== $value,
        );
    }
}

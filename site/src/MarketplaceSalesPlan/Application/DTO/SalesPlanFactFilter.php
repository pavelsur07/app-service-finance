<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Application\DTO;

use App\MarketplaceSalesPlan\Exception\InvalidSalesPlanException;

/**
 * Фильтр вкладки «РнП»: период (по умолчанию текущий месяц, не больше 366 дней), шаг «Динамики» (день,
 * ISO-неделя, месяц), вид, маркетплейс, поиск, теги, SKU маркетплейса (`канал:SKU`, все размеры SKU),
 * сортировка вида «Товары»; `listingId` — один листинг (дни боковой панели «План»).
 */
final readonly class SalesPlanFactFilter
{
    public const int MAX_DAYS = 366;
    public const int MAX_SKUS = 500;
    private const string SKU_PATTERN = '/^(ozon|wildberries):[^\s\p{Cc}]{1,100}$/u';
    public const array STEPS = ['day' => 'Дни', 'week' => 'Недели', 'month' => 'Месяцы'];
    public const array VIEWS = ['dynamics' => 'Динамика', 'listings' => 'Товары'];
    public const array SORTS = ['plan_qty', 'fact_qty', 'qty_dev', 'qty_pct', 'plan_amount', 'fact_amount', 'amount_dev', 'amount_pct', 'plan_gross', 'fact_gross', 'gross_dev'];

    /**
     * @param list<string> $tagIds
     * @param list<string> $skus `канал:SKU маркетплейса`
     */
    public function __construct(
        public \DateTimeImmutable $from,
        public \DateTimeImmutable $to,
        public string $step = 'day',
        public string $view = 'dynamics',
        public ?string $channel = null,
        public string $search = '',
        public array $tagIds = [],
        public string $sort = 'plan_qty',
        public string $dir = 'desc',
        public ?string $listingId = null,
        public array $skus = [],
    ) {
    }

    /**
     * @param array<string, mixed> $query
     */
    public static function fromQuery(array $query, \DateTimeImmutable $today): self
    {
        $from = self::date($query['from'] ?? null) ?? new \DateTimeImmutable($today->format('Y-m-01'));
        $to = self::date($query['to'] ?? null) ?? $from->modify('last day of this month');
        if ($from > $to) {
            throw new InvalidSalesPlanException('Начало периода позже конца.');
        }
        if ($from->diff($to)->days + 1 > self::MAX_DAYS) {
            throw new InvalidSalesPlanException(sprintf('Период — не больше %d дней.', self::MAX_DAYS));
        }
        $step = self::choice($query, 'step', 'day');
        if (!isset(self::STEPS[$step])) {
            throw new InvalidSalesPlanException('Шаг — дни, недели или месяцы.');
        }
        $view = self::choice($query, 'view', 'dynamics');
        if (!isset(self::VIEWS[$view])) {
            throw new InvalidSalesPlanException('Вид — «Динамика» или «Товары».');
        }
        $plan = SalesPlanPageFilter::fromQuery(['channel' => $query['channel'] ?? null, 'q' => $query['q'] ?? null, 'tags' => $query['tags'] ?? null], $today);
        $sort = self::choice($query, 'sort', 'plan_qty');

        return new self(
            $from,
            $to,
            $step,
            $view,
            $plan->channel,
            $plan->search,
            $plan->tagIds,
            \in_array($sort, self::SORTS, true) ? $sort : 'plan_qty',
            'asc' === ($query['dir'] ?? null) ? 'asc' : 'desc',
            skus: self::skus($query['skus'] ?? null),
        );
    }

    public function days(): int
    {
        return (int) $this->from->diff($this->to)->days + 1;
    }

    /**
     * @param array<string, string> $override
     *
     * @return array<string, string|list<string>> параметры ссылки без пустых и умолчаний сортировки
     */
    public function toQuery(array $override = []): array
    {
        $query = [
            'from' => $this->from->format('Y-m-d'),
            'to' => $this->to->format('Y-m-d'),
            'step' => $this->step,
            'view' => $this->view,
            'channel' => $this->channel ?? '',
            'q' => $this->search,
            'tags' => $this->tagIds,
            'skus' => $this->skus,
            'sort' => 'plan_qty' === $this->sort ? '' : $this->sort,
            'dir' => 'desc' === $this->dir ? '' : $this->dir,
        ];

        return array_filter($override + $query, static fn (string|array $value): bool => '' !== $value && [] !== $value);
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if (null === $value || '' === $value) {
            return null;
        }
        $date = \is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if (false === $date || $date->format('Y-m-d') !== $value) {
            throw new InvalidSalesPlanException('Дата — в виде ГГГГ-ММ-ДД.');
        }

        return $date;
    }

    /**
     * @return list<string> `канал:SKU` без мусора и повторов, не больше {@see self::MAX_SKUS}
     */
    private static function skus(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }
        $skus = array_map(static fn (mixed $sku): string => \is_string($sku) ? trim($sku) : '', $value);

        return \array_slice(array_values(array_unique(array_filter($skus, static fn (string $sku): bool => 1 === preg_match(self::SKU_PATTERN, $sku)))), 0, self::MAX_SKUS);
    }

    /**
     * @param array<string, mixed> $query
     */
    private static function choice(array $query, string $key, string $default): string
    {
        return \is_string($query[$key] ?? null) && '' !== $query[$key] ? $query[$key] : $default;
    }
}

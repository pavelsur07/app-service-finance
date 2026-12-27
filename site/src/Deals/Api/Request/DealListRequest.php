<?php

declare(strict_types=1);

namespace App\Deals\Api\Request;

use App\Deals\Enum\DealChannel;
use App\Deals\Enum\DealStatus;
use App\Deals\Service\DealFilter;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Фильтры и страница реестра сделок (GET /api/deals). Имена — как в адресе страницы `/deals`,
 * пустая строка — «без фильтра».
 */
final readonly class DealListRequest
{
    public function __construct(
        #[Assert\Date]
        public ?string $dateFrom = null,
        #[Assert\Date]
        public ?string $dateTo = null,
        #[Assert\Choice(callback: 'statuses')]
        public ?string $status = null,
        #[Assert\Choice(callback: 'channels')]
        public ?string $channel = null,
        // Верхняя граница — чтобы смещение (page - 1) * limit не вышло за int.
        #[Assert\Range(min: 1, max: 1_000_000)]
        public int $page = 1,
        #[Assert\Range(min: 1, max: 200)]
        public int $limit = 20,
        #[Assert\Length(max: 255)] public string $q = '',
        #[Assert\Choice(['date', 'amount', 'margin'])] public string $sort = 'date',
        #[Assert\Choice(['asc', 'desc'])] public string $dir = 'desc',
    ) {
    }

    /**
     * Choice, в отличие от остальных проверок, пустую строку не пропускает.
     *
     * @return list<string>
     */
    public static function statuses(): array
    {
        return [...array_column(DealStatus::cases(), 'value'), ''];
    }

    /** @return list<string> */
    public static function channels(): array
    {
        return [...array_column(DealChannel::cases(), 'value'), ''];
    }

    public function filter(): DealFilter
    {
        $filter = new DealFilter();
        $filter->dateFrom = self::date($this->dateFrom);
        $filter->dateTo = self::date($this->dateTo);
        $filter->status = DealStatus::tryFrom($this->status ?? '');
        $filter->channel = DealChannel::tryFrom($this->channel ?? '');
        $filter->q = trim($this->q);
        $filter->sort = $this->sort;
        $filter->dir = $this->dir;
        $filter->page = $this->page;
        $filter->limit = $this->limit;

        return $filter;
    }

    private static function date(?string $value): ?\DateTimeImmutable
    {
        return null === $value || '' === $value ? null : new \DateTimeImmutable($value);
    }
}

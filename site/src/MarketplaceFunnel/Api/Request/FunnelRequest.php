<?php

declare(strict_types=1);

namespace App\MarketplaceFunnel\Api\Request;

use App\MarketplaceFunnel\Exception\ActiveCompanyChangedException;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Параметры экрана «Воронка продаж»: `GET /api/marketplace-funnel` и `…/export`.
 *
 * Имена — как в адресе страницы `/marketplace/funnel`: остров держит состояние в адресе.
 * Пустая строка — «без фильтра».
 */
final readonly class FunnelRequest
{
    /** Ступени экрана — они же колонки сортировки. */
    public const SORTS = ['impressions', 'card_views', 'cart_adds', 'orders', 'revenue_minor', 'buyouts', 'cancels', 'returns'];

    public function __construct(
        #[Assert\Date]
        public ?string $from = null,
        #[Assert\Date]
        public ?string $to = null,
        #[Assert\Length(max: 32)]
        public string $channel = '',
        #[Assert\Length(max: 32)]
        public string $source = 'total',
        #[Assert\Length(max: 255)]
        public string $q = '',
        #[Assert\Choice(choices: self::SORTS)]
        public string $sort = 'orders',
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

    /** Активную компанию сменили в другой вкладке — 409, а не отчёт другой компании под прежней шапкой. */
    public function assertCompany(string $activeCompanyId): void
    {
        if ('' !== $this->company && $this->company !== $activeCompanyId) {
            throw new ActiveCompanyChangedException();
        }
    }

    /**
     * Период, когда в запросе его нет: последние 30 дней по вчера. Его же страница отдаёт острову.
     *
     * @return array{from: string, to: string} Y-m-d
     */
    public static function defaultPeriod(\DateTimeImmutable $today): array
    {
        return ['from' => $today->modify('-30 days')->format('Y-m-d'), 'to' => $today->modify('-1 day')->format('Y-m-d')];
    }

    /** @return array{\DateTimeImmutable, \DateTimeImmutable} */
    public function period(\DateTimeImmutable $today): array
    {
        $default = self::defaultPeriod($today);

        return [
            new \DateTimeImmutable(($this->from ?: $default['from']).' 00:00:00'),
            new \DateTimeImmutable(($this->to ?: $default['to']).' 00:00:00'),
        ];
    }
}

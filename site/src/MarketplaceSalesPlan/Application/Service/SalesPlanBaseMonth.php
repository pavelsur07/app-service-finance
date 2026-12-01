<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Application\Service;

use App\Marketplace\Facade\MarketplaceFacade;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanBaseSuggestion;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFactFilter;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanPageFilter;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanPageRow;
use App\Shared\Domain\ValueObject\Money;
use Symfony\Component\Clock\ClockInterface;

/**
 * «По месяцу-основе» боковой панели «План»: месяц плана одного листинга по факту выбранного месяца. Только
 * читает — записывает «Разложить по дням» (весь объём основы поровну по дням месяца плана).
 */
final readonly class SalesPlanBaseMonth
{
    public const int MONTHS = 12;

    public function __construct(
        private SalesPlanFactBuilder $facts,
        private MarketplaceFacade $marketplace,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array<string, string> ГГГГ-ММ → «ноябрь 2026»: 12 месяцев до месяца плана, не позже прошлого
     *                               календарного, новые первыми
     */
    public function choices(SalesPlanPageFilter $plan): array
    {
        $last = min($plan->firstDay(), new \DateTimeImmutable($this->clock->now()->format('Y-m-01')));
        $choices = [];
        for ($i = 1; $i <= self::MONTHS; ++$i) {
            $month = $last->modify(sprintf('-%d months', $i))->format('Y-m');
            $choices[$month] = (new SalesPlanPageFilter($month))->monthLabel();
        }

        return $choices;
    }

    /**
     * `null` — месяц не из {@see choices()}. Листинг — строка страницы, то есть уже проверен на компанию.
     */
    public function suggest(string $companyId, SalesPlanPageRow $row, SalesPlanPageFilter $plan, string $base): ?SalesPlanBaseSuggestion
    {
        $label = $this->choices($plan)[$base] ?? null;
        if (null === $label) {
            return null;
        }
        $month = new SalesPlanPageFilter($base);
        // ponytail: строит «РнП» месяца (когорты компании по маркетплейсу листинга) ради одной строки — терпимо
        // по клику «Подставить»; тормозит — запрос когорт по SKU листинга.
        $report = $this->facts->build($companyId, new SalesPlanFactFilter($month->firstDay(), $month->lastDay(), step: 'month', channel: $row->channel, listingId: $row->listingId));
        $period = $report->rows[0] ?? null;
        $price = $this->marketplace->getCostPricesForListingsOnDate($companyId, [$row->listingId], $plan->firstDay())[$row->listingId] ?? null;

        return new SalesPlanBaseSuggestion(
            $base,
            $label,
            $report->total->fact->qty,
            $report->total->fact->averageCheckMinor(),
            null === $price ? null : Money::fromString($price, 'RUB')->amountMinor(),
            null !== $period && $period->maturing,
            (null !== $period && $period->beforeFact) || null === ($report->factSince[$row->channel] ?? null),
        );
    }
}

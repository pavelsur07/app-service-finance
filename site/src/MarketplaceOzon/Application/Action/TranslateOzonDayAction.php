<?php

declare(strict_types=1);

namespace App\MarketplaceOzon\Application\Action;

use App\Marketplace\Facade\MarketplaceFacade;
use App\MarketplaceOperations\Application\DTO\DayOperations;
use App\MarketplaceOperations\Application\DTO\OperationInput;
use App\MarketplaceOperations\Enum\CascadeLevel;
use App\MarketplaceOperations\Enum\OperationKind;
use App\MarketplaceOperations\Facade\MarketplaceOperationsFacadeInterface;
use App\MarketplaceOrders\Facade\MarketplaceOrdersFacadeInterface;
use App\MarketplaceOzon\Domain\AccrualByDayTranslator;
use App\MarketplaceOzon\Domain\AccrualComponent;
use App\MarketplaceOzon\Domain\AdsStatisticsShares;
use App\MarketplaceOzon\Domain\OzonAdsPrepayment;
use App\MarketplaceOzon\Infrastructure\Query\OzonTranslationStore;
use App\MarketplaceRawFacts\Application\DTO\SourceFactRecord;
use App\MarketplaceRawFacts\Application\DTO\SourcePeriod;
use App\MarketplaceRawFacts\Facade\MarketplaceRawFactsFacadeInterface;
use App\Shared\Domain\ValueObject\Money;

/**
 * Один день кабинета: факты by-day → канон + карантин + итоги дня. Транзакцией владеет
 * вызывающая команда; блокировку дня берёт `replaceDay`. Повтор даёт тот же результат.
 */
final readonly class TranslateOzonDayAction
{
    public const RESOURCE = 'ozon.finance.accrual-by-day';
    public const CHANNEL = 'ozon';

    public function __construct(
        private MarketplaceRawFactsFacadeInterface $sourceFacts,
        private MarketplaceOperationsFacadeInterface $operations,
        private MarketplaceFacade $marketplace,
        private OzonTranslationStore $store,
        private AccrualByDayTranslator $translator,
        private MarketplaceOrdersFacadeInterface $orders,
    ) {
    }

    /** Рекламные ресурсы дня, по которым переводится день: их ревизии — в `moz_day.ads_revision` (сумма). */
    public const ADS_RESOURCES = [AdsStatisticsShares::RESOURCE, AdsStatisticsShares::ORDERS_RESOURCE, OzonAdsPrepayment::EXPENSE_RESOURCE];

    /** Допуск сверки отчёта по заказам с начислениями дня, копейки. */
    public const ORDERS_TOLERANCE_MINOR = 100;

    /**
     * `$adsRevisions` — текущие ревизии рекламных ресурсов того же дня (`ADS_RESOURCES`, нет — нет ключа): CPC и
     * оплата за заказ разносятся по SKU пропорционально расходу из своего отчёта, расход из предоплаты — из отчёта расходов.
     *
     * @param array<string, int> $adsRevisions
     *
     * @return array{operations: int, quarantined: int, unresolved: int}
     */
    public function __invoke(SourcePeriod $period, array $adsRevisions = []): array
    {
        $date = $period->periodKey;
        $facts = $this->sourceFacts->activeFacts($period->companyId, $period->connectionRef, self::RESOURCE, $date);
        $payloads = fn (string $resource): array => isset($adsRevisions[$resource]) ? array_column(array_map(
            static fn (SourceFactRecord $fact): array => [$fact->sourceKey, $fact->payload],
            $this->sourceFacts->activeFacts($period->companyId, $period->connectionRef, $resource, $date),
        ), 1, 0) : [];
        $adsSpend = AdsStatisticsShares::spendBySku($payloads(AdsStatisticsShares::RESOURCE));
        $ordersLoaded = isset($adsRevisions[AdsStatisticsShares::ORDERS_RESOURCE]);
        $ordersSpend = AdsStatisticsShares::spendBySku($payloads(AdsStatisticsShares::ORDERS_RESOURCE));
        $expenseLoaded = isset($adsRevisions[OzonAdsPrepayment::EXPENSE_RESOURCE]);
        $expense = $payloads(OzonAdsPrepayment::EXPENSE_RESOURCE);

        // ponytail: итоги дня в рублях — у кабинетов Ozon (РФ) другой валюты нет; Money::add
        // бросит на чужой валюте, день упадёт с ошибкой, а не посчитается неверно.
        $canon = $quarantined = Money::fromMinor(0, 'RUB');
        $components = [];
        foreach ($facts as $fact) {
            foreach ($this->translator->translate($fact->sourceKey, $fact->payload) as $component) {
                // Пополнение предоплаты — аванс: расход приходит по дням из отчёта расходов. Дня без отчёта расходов
                // (до 01.10.2026) это не касается — там пополнение остаётся расходом, как раньше.
                if ($expenseLoaded && OzonAdsPrepayment::TOP_UP_SOURCE_TYPE === $component->sourceType) {
                    $component = new AccrualComponent($component->sourceType, $component->amount, $component->sourceKey, null, null, OperationKind::ADS_SETTLEMENT);
                }
                $components[] = $component;
            }
        }
        $estimate = $ordersLoaded ? [] : $this->estimateWeights($period, $date, $components);
        $unresolved = 0;
        if ($expenseLoaded) {
            $prepayment = OzonAdsPrepayment::components($expense, [] === $expense ? [] : $this->campaignTypes($period, $date));
            foreach ($prepayment as $component) {
                if (OzonAdsPrepayment::SOURCE_TYPE_PREFIX.OzonAdsPrepayment::UNKNOWN_CAMPAIGN === $component->sourceType) {
                    ++$unresolved; // кампании нет в снимке: `--relink` переведёт день, когда снимок появится
                }
            }
            array_push($components, ...$prepayment);
        }

        $skus = array_values(array_unique(array_merge(
            array_filter(array_map(static fn (AccrualComponent $c): ?string => $c->sku, $components)),
            array_map('strval', array_keys($adsSpend + $ordersSpend + $estimate)),
        )));
        $kinds = $this->store->resolveKinds(array_values(array_unique(array_map(
            static fn (AccrualComponent $c): string => $c->sourceType,
            array_filter($components, static fn (AccrualComponent $c): bool => null === $c->kind),
        ))), $period->companyId, $date);
        $listings = [];
        foreach ($this->marketplace->findListingsByMarketplaceSkus($period->companyId, self::CHANNEL, $skus) as $sku => $found) {
            // ponytail: несколько листингов на один SKU Ozon — берём первый по id; считать, если встретится
            usort($found, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
            $listings[(string) $sku] = $found[0]['id'];
        }

        // Веса по листингам; доля SKU без листинга остаётся без SKU (ключ '').
        $weights = static function (array $bySku) use ($listings): array {
            $out = [];
            foreach ($bySku as $sku => $minor) {
                $key = $listings[(string) $sku] ?? '';
                $out[$key] = ($out[$key] ?? 0) + $minor;
            }

            return $out;
        };
        // Оплата за заказ (тип 54 и предоплата SEARCH_PROMO / ALL_SKU_PROMO) — по заказанным SKU из отчётов Ozon.
        // Отчёт загружен, но не сходится с начислениями — по отчёту только то, что в нём есть, разница остаётся без SKU
        // (гейт). Отчёта ещё нет — оценка по заказанному за день, нет заказов — по выручке.
        // ponytail: веса общие на оба вида кампаний — по SKU точно, пока отчёты равны начислениям дня; при
        // расхождении (и ради копеек округления каждого начисления) делить по `unit_number` начисления (id кампании).
        $charged = 0;
        foreach ($components as $component) {
            if (null === $component->sku && OperationKind::ADS_PAY_PER_ORDER === ($component->kind ?? $kinds[$component->sourceType] ?? null)) {
                $charged -= $component->amount->amountMinor();
            }
        }
        if ($ordersLoaded) {
            $ordersDiff = array_sum($ordersSpend) - $charged;
            $ordersShares = $weights($ordersSpend);
            if (-$ordersDiff > self::ORDERS_TOLERANCE_MINOR) {
                $ordersShares[''] = ($ordersShares[''] ?? 0) - $ordersDiff;
            }
            $ordersAllocation = [$ordersShares, AdsStatisticsShares::ORDERS_ALLOCATION_KEY];
        } else {
            $ordersAllocation = [$weights($estimate), MarketplaceOperationsFacadeInterface::ESTIMATE_ALLOCATION_KEY];
        }
        $allocation = [
            OperationKind::ADS_CPC->value => [$weights($adsSpend), AdsStatisticsShares::ALLOCATION_KEY],
            OperationKind::ADS_PAY_PER_ORDER->value => $ordersAllocation,
        ];

        $operations = [];
        $quarantine = [];
        foreach ($components as $component) {
            $kind = $component->kind ?? $kinds[$component->sourceType] ?? null;
            if (null === $kind) {
                $row = $quarantine[$component->sourceType] ?? ['amountMinor' => 0, 'currency' => $component->amount->currency(), 'rows' => 0, 'refs' => []];
                $row['amountMinor'] += $component->amount->amountMinor();
                ++$row['rows'];
                $row['refs'][] = $component->sourceKey;
                $quarantine[$component->sourceType] = $row;
                $quarantined = $quarantined->add($component->amount);
                continue;
            }

            $listingId = null === $component->sku ? null : ($listings[$component->sku] ?? null);
            if (null !== $component->sku && null === $listingId) {
                ++$unresolved;
            }
            [$shares, $allocationKey] = $allocation[$kind->value] ?? [[], null];
            if (null === $component->sku && [] !== $shares) {
                if (isset($shares[''])) {
                    ++$unresolved; // SKU отчёта без листинга: `--relink` переведёт день, когда листинг появится
                }
                foreach (AdsStatisticsShares::split($component->amount->amountMinor(), $shares) as $key => $minor) {
                    $operations[] = new OperationInput($kind, $component->sourceType, Money::fromMinor($minor, $component->amount->currency()), [$component->sourceKey],
                        '' === $key ? null : $key, null, '' === $key ? null : $allocationKey);
                }
            } else {
                $operations[] = new OperationInput($kind, $component->sourceType, $component->amount, [$component->sourceKey], $listingId, $component->quantity);
            }
            // Справочность — по итоговому виду: решение по коду тоже может назначить справочный (ads_settlement).
            if (CascadeLevel::INFO !== $kind->level()) {
                $canon = $canon->add($component->amount);
            }
        }

        $total = $canon->add($quarantined);

        $this->operations->replaceDay(new DayOperations(
            $period->companyId,
            self::CHANNEL,
            $period->connectionRef,
            new \DateTimeImmutable($date),
            AccrualByDayTranslator::RULES_VERSION,
            $operations,
        ));

        $this->store->saveDay($period->companyId, $period->connectionRef, $date, AccrualByDayTranslator::RULES_VERSION, [
            'revision' => $period->revision,
            'adsRevision' => array_sum($adsRevisions),
            'facts' => \count($facts),
            'totalMinor' => $total->amountMinor(),
            'canonMinor' => $canon->amountMinor(),
            'quarantineMinor' => $quarantined->amountMinor(),
            'currency' => $total->currency(),
            'unresolved' => $unresolved,
        ], $quarantine);

        return ['operations' => \count($operations), 'quarantined' => \count($quarantine), 'unresolved' => $unresolved];
    }

    /**
     * Вид кампаний из снимков `ozon.ads.campaigns`: ближайший ранний, снимок дня и следующего (кампания, созданная
     * днём, есть только в нём; к следующему дню кампания может уйти в архив — её вид остаётся из раннего).
     *
     * @return array<string, string> id кампании => advObjectType
     */
    private function campaignTypes(SourcePeriod $period, string $date): array
    {
        $days = [];
        foreach ($this->sourceFacts->periods(OzonAdsPrepayment::CAMPAIGNS_RESOURCE, $period->companyId) as $snapshot) {
            if ($snapshot->connectionRef === $period->connectionRef) {
                $days[] = $snapshot->periodKey;
            }
        }
        sort($days);
        $after = array_values(array_filter($days, static fn (string $d): bool => $d >= $date));
        $before = array_values(array_filter($days, static fn (string $d): bool => $d < $date));
        $chosen = [...\array_slice($before, -1), ...\array_slice($after, 0, 2)];

        $types = [];
        foreach ($chosen as $day) {
            foreach ($this->sourceFacts->activeFacts($period->companyId, $period->connectionRef, OzonAdsPrepayment::CAMPAIGNS_RESOURCE, $day) as $fact) {
                $types[trim((string) ($fact->payload['id'] ?? ''))] = trim((string) ($fact->payload['advObjectType'] ?? ''));
            }
        }

        return $types;
    }

    /**
     * Оценка оплаты за заказ до отчёта Ozon: заказано за день по SKU (сумма заказов), нет заказов — выручка дня.
     *
     * @param list<AccrualComponent> $components
     *
     * @return array<string, int> sku => вес
     */
    private function estimateWeights(SourcePeriod $period, string $date, array $components): array
    {
        $weights = [];
        $day = new \DateTimeImmutable($date);
        // ponytail: заказы компании по всем кабинетам Ozon — у компаний один кабинет; фильтр кабинета, когда будет второй
        foreach ($this->orders->cohortRows($period->companyId, $day, $day, self::CHANNEL) as $row) {
            if (($row->orderedAmountMinor ?? 0) > 0) {
                $weights[$row->marketplaceSku] = ($weights[$row->marketplaceSku] ?? 0) + (int) $row->orderedAmountMinor;
            }
        }
        if ([] !== $weights) {
            return $weights;
        }
        foreach ($components as $component) {
            if (OperationKind::SALE === $component->kind && null !== $component->sku && $component->amount->amountMinor() > 0) {
                $weights[$component->sku] = ($weights[$component->sku] ?? 0) + $component->amount->amountMinor();
            }
        }

        return $weights;
    }
}

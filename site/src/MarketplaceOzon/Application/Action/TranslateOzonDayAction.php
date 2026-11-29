<?php

declare(strict_types=1);

namespace App\MarketplaceOzon\Application\Action;

use App\Marketplace\Facade\MarketplaceFacade;
use App\MarketplaceOperations\Application\DTO\DayOperations;
use App\MarketplaceOperations\Application\DTO\OperationInput;
use App\MarketplaceOperations\Enum\CascadeLevel;
use App\MarketplaceOperations\Enum\OperationKind;
use App\MarketplaceOperations\Facade\MarketplaceOperationsFacadeInterface;
use App\MarketplaceOzon\Domain\AccrualByDayTranslator;
use App\MarketplaceOzon\Domain\AccrualComponent;
use App\MarketplaceOzon\Domain\AdsStatisticsShares;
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
    ) {
    }

    /**
     * `$adsRevision` — текущая ревизия статистики рекламы того же дня (0 — нет): CPC кабинета
     * разносится по SKU пропорционально расходу из неё.
     *
     * @return array{operations: int, quarantined: int, unresolved: int}
     */
    public function __invoke(SourcePeriod $period, int $adsRevision = 0): array
    {
        $date = $period->periodKey;
        $facts = $this->sourceFacts->activeFacts($period->companyId, $period->connectionRef, self::RESOURCE, $date);
        $adsSpend = 0 === $adsRevision ? [] : AdsStatisticsShares::spendBySku(array_map(
            static fn (SourceFactRecord $fact): array => $fact->payload,
            $this->sourceFacts->activeFacts($period->companyId, $period->connectionRef, AdsStatisticsShares::RESOURCE, $date),
        ));

        // ponytail: итоги дня в рублях — у кабинетов Ozon (РФ) другой валюты нет; Money::add
        // бросит на чужой валюте, день упадёт с ошибкой, а не посчитается неверно.
        $canon = $quarantined = Money::fromMinor(0, 'RUB');
        $components = [];
        foreach ($facts as $fact) {
            foreach ($this->translator->translate($fact->sourceKey, $fact->payload) as $component) {
                $components[] = $component;
            }
        }

        $serviceTypes = array_values(array_unique(array_map(
            static fn (AccrualComponent $c): string => $c->sourceType,
            array_filter($components, static fn (AccrualComponent $c): bool => null === $c->kind),
        )));
        $kinds = $this->store->resolveKinds($serviceTypes, $period->companyId, $date);

        $skus = array_values(array_unique(array_merge(
            array_filter(array_map(static fn (AccrualComponent $c): ?string => $c->sku, $components)),
            array_map('strval', array_keys($adsSpend)),
        )));
        $listings = [];
        foreach ($this->marketplace->findListingsByMarketplaceSkus($period->companyId, self::CHANNEL, $skus) as $sku => $found) {
            // ponytail: несколько листингов на один SKU Ozon — берём первый по id; считать, если встретится
            usort($found, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
            $listings[(string) $sku] = $found[0]['id'];
        }

        // Веса CPC по листингам; расход SKU без листинга остаётся без SKU (ключ '').
        $adsWeights = [];
        foreach ($adsSpend as $sku => $minor) {
            $key = $listings[(string) $sku] ?? '';
            $adsWeights[$key] = ($adsWeights[$key] ?? 0) + $minor;
        }
        // Оплата за заказ (тип 54: ALL_SKU_PROMO и SEARCH_PROMO) — по проданным штукам SKU за день.
        // ponytail: ALL_SKU_PROMO — по продажам всех SKU, а не только товаров кампании, SEARCH_PROMO — не на
        // заказанный SKU; точнее — отчёт заказов и список товаров кампании из ozon-fetcher (этап 6.1b).
        $salesWeights = [];
        foreach ($components as $component) {
            if (OperationKind::SALE === $component->kind && null !== $component->sku && ($component->quantity ?? 0) > 0) {
                $key = $listings[$component->sku] ?? '';
                $salesWeights[$key] = ($salesWeights[$key] ?? 0) + (int) $component->quantity;
            }
        }
        $allocation = [
            OperationKind::ADS_CPC->value => [$adsWeights, AdsStatisticsShares::ALLOCATION_KEY],
            OperationKind::ADS_PAY_PER_ORDER->value => [$salesWeights, AdsStatisticsShares::SALES_ALLOCATION_KEY],
        ];

        $operations = [];
        $quarantine = [];
        $unresolved = 0;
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
            [$weights, $allocationKey] = $allocation[$kind->value] ?? [[], null];
            if (null === $component->sku && [] !== $weights) {
                foreach (AdsStatisticsShares::split($component->amount->amountMinor(), $weights) as $key => $minor) {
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
            'adsRevision' => $adsRevision,
            'facts' => \count($facts),
            'totalMinor' => $total->amountMinor(),
            'canonMinor' => $canon->amountMinor(),
            'quarantineMinor' => $quarantined->amountMinor(),
            'currency' => $total->currency(),
            'unresolved' => $unresolved,
        ], $quarantine);

        return ['operations' => \count($operations), 'quarantined' => \count($quarantine), 'unresolved' => $unresolved];
    }
}

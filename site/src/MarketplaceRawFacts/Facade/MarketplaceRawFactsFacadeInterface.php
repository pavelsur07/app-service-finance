<?php

declare(strict_types=1);

namespace App\MarketplaceRawFacts\Facade;

use App\MarketplaceRawFacts\Application\DTO\SourceFactRecord;
use App\MarketplaceRawFacts\Application\DTO\SourcePeriod;
use App\MarketplaceRawFacts\Application\DTO\SourcePeriodFact;

/**
 * Чтение принятых фактов — для переводчиков каналов. Только чтение, транзакции не нужны.
 */
interface MarketplaceRawFactsFacadeInterface
{
    /**
     * Периоды ресурса с текущей ревизией: все компании (переводчик, гейт) или одна (экран качества).
     *
     * @companyScopeExempt без `$companyId` — переводчик и гейт обходят все компании (cron)
     *
     * @return list<SourcePeriod>
     */
    public function periods(string $resourceType, ?string $companyId = null): array;

    /**
     * Действующие записи текущей ревизии периода, по `source_key`.
     *
     * @return list<SourceFactRecord>
     */
    public function activeFacts(string $companyId, string $connectionRef, string $resourceType, string $periodKey): array;

    /**
     * Действующие записи текущих ревизий периодов [`$fromKey`; `$toKey`] всех кабинетов компании — одним
     * запросом; ключи периодов сравниваются как строки (день `YYYY-MM-DD`).
     *
     * @return list<SourcePeriodFact> по кабинету, периоду и `source_key`
     */
    public function activeFactsInRange(string $companyId, string $resourceType, string $fromKey, string $toKey): array;

    /**
     * Непустой снимок общего справочника с самым поздним временем публикации источником.
     *
     * @companyScopeExempt только общие справочники источников
     *
     * @return list<SourceFactRecord>
     */
    public function latestReferenceFacts(string $resourceType): array;
}

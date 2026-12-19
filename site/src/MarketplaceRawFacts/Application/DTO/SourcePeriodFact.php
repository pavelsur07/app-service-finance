<?php

declare(strict_types=1);

namespace App\MarketplaceRawFacts\Application\DTO;

/**
 * Действующая запись источника вместе с периодом и кабинетом — выборка по диапазону периодов.
 */
final readonly class SourcePeriodFact
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public string $connectionRef,
        public string $periodKey,
        public string $sourceKey,
        public array $payload,
    ) {
    }
}

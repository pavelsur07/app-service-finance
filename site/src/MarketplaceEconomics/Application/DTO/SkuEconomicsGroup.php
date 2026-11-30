<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Application\DTO;

use App\MarketplaceEconomics\Domain\SkuMetrics;

/**
 * Группа отчёта R1 — категория или тег листинга: сумма строк её листингов. У листинга одна категория,
 * но может быть несколько тегов — тогда он входит в каждую свою группу тегов.
 */
final readonly class SkuEconomicsGroup
{
    /**
     * @param string|null $id id категории или тега; null — «Без категории» / «Без тегов»
     * @param list<SkuEconomicsRow> $rows листинги группы в порядке отчёта
     */
    public function __construct(
        public ?string $id,
        public string $name,
        public SkuMetrics $current,
        public SkuMetrics $previous,
        public array $rows,
    ) {
    }
}

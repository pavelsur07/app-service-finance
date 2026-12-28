<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Domain;

use App\MarketplaceOperations\Enum\CascadeLevel;

/**
 * Уровень строки витрины (`REPORTS.md` §1): выручка → валовая (себестоимость) → МД1 → МД2 → полная
 * (общие). `info` (СПП, соинвестирование) — справочно, в итоги не входит. `external` — деньги вне
 * маркетплейса. В СМ2 входят вознаграждение и потеря товара. Уровень исключён из сверки с каноном.
 */
enum EconomicsLevel: string
{
    case REVENUE = 'revenue';
    case COST_PRICE = 'cost_price';
    case MD1 = 'md1';
    case MD2 = 'md2';
    case OVERHEAD = 'overhead';
    case INFO = 'info';
    case EXTERNAL = 'external';

    /** Уровни вне тождества «Σ витрины = Σ канона» — для SQL `level NOT IN …`. */
    public const OUT_OF_CANON_SQL = "('cost_price', 'info', 'external')";

    public static function fromCascade(CascadeLevel $level): self
    {
        return match ($level) {
            CascadeLevel::REVENUE => self::REVENUE,
            CascadeLevel::MD1 => self::MD1,
            CascadeLevel::MD2 => self::MD2,
            CascadeLevel::OVERHEAD => self::OVERHEAD,
            CascadeLevel::INFO => self::INFO,
        };
    }
}

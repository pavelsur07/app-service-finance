import { formatDecimal } from '@/react/shared/format/amount';
import { formatDateRu } from '@/react/shared/period/periodPresets';

export { formatDateRu };

/** Число как Twig `vf_number(decimals)`: `1234.5` → `1 234,5`. */
export function formatNumber(value: number, decimals = 0): string {
    return formatDecimal(value.toFixed(decimals), decimals);
}

/** Процент с одним знаком: `95.8` → `95,8 %`; нет значения — «—». */
export function formatPercent(value: number | string | null): string {
    if (value === null) {
        return '—';
    }

    return `${typeof value === 'number' ? formatNumber(value, 1) : formatDecimal(value, 1)} %`;
}

/** «01.12.2026 — 18.12.2026». */
export function periodText(from: string, to: string): string {
    return `${formatDateRu(from)} — ${formatDateRu(to)}`;
}

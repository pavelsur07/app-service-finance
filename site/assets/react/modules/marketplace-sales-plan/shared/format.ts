import { formatDecimal } from '@/react/shared/format/amount';
import { formatDateRu } from '@/react/shared/period/periodPresets';

/** Целое число; `null` — данных нет. */
export function count(value: number | null): string {
    return value === null ? '—' : formatDecimal(String(value), 0);
}

/** Рубли десятичной строкой; `null` — «—». */
export function money(value: string | null, decimals: number): string {
    return value === null ? '—' : formatDecimal(value, decimals);
}

/** Процент выполнения с одним знаком; план 0 — «—». */
export function percent(value: string | null): string {
    return value === null ? '—' : formatDecimal(value, 1);
}

/** Провал — меньше 90 %; красится только закрытая строка с полным фактом. */
export function isFailed(completion: string | null, row: { maturing: boolean; fact_incomplete: boolean }): boolean {
    return completion !== null && Number(completion) < 90 && !row.maturing && !row.fact_incomplete;
}

/** `2026-12-07` → `07.12`. */
export function dayMonth(date: string): string {
    return formatDateRu(date).slice(0, 5);
}

interface Product {
    sku: string | null;
    supplier_sku: string | null;
    size: string | null;
}

/** Артикул (без него — SKU) и размер. */
export function productTitle({ sku, supplier_sku, size }: Product): string {
    return [supplier_sku ?? sku ?? '', size ?? ''].filter((part) => part !== '').join(' · ');
}

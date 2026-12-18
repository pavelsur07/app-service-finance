import { formatDecimal } from '@/react/shared/format/amount';

/** Целое, как Twig `vf_number`. */
export function num(value: number): string {
    return formatDecimal(String(value), 0);
}

/** Процент с одним знаком, как на прежней странице; нет значения — прочерк. */
export function pct(value: number | null): string {
    // toFixed: число из JSON в десятичную запись без экспоненты
    return value === null ? '—' : `${formatDecimal(value.toFixed(4), 1)} %`;
}

/** Остатки Inventory в штуках с точностью до тысячной. */
export function stockQty(value: number | null): string {
    return value === null ? '—' : formatDecimal(value.toFixed(3), 3).replace(/,?0+$/, '');
}

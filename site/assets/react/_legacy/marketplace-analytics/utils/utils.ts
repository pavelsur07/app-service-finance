import { buildMonthPresets, toDateStr } from '@/react/shared/period/periodPresets';
export { formatMoney, formatQty } from '@/react/shared/format/number';

export function formatDate(dateStr: string | null | undefined): string {
    if (!dateStr) return '—';

    const parts = dateStr.split('-');
    if (parts.length !== 3) return dateStr;

    return `${parts[2]}.${parts[1]}.${parts[0]}`;
}

/**
 * Дефолтный диапазон дат: последние 30 дней (вчерашний день — 30 дней назад)
 */
export function getDefaultDateRange(): { dateFrom: string; dateTo: string } {
    const today = new Date();
    const dateTo = new Date(today);
    dateTo.setDate(today.getDate() - 1);

    const dateFrom = new Date(dateTo);
    dateFrom.setDate(dateTo.getDate() - 29);

    return {
        dateFrom: toDateStr(dateFrom),
        dateTo: toDateStr(dateTo),
    };
}

/** Диапазон дат текущего полного месяца. */
export function getMonthRange(): { from: string; to: string } {
    const { from, to } = buildMonthPresets()[0];

    return { from, to };
}

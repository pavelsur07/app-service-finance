import { currencySymbol, formatDecimal } from '@/react/shared/format/amount';
import { formatDateRu, resolvePeriodDraft } from '@/react/shared/period/periodPresets';
import type { AccountGap, Period } from './accountBalances.types';

/** Период из адреса. Неверная или пустая дата — граница по умолчанию, перепутанные — по порядку: старые ссылки открываются. */
export function readPeriod(search: string, fallback: Period): Period {
    const params = new URLSearchParams(search);
    const date = (name: 'from' | 'to'): string => {
        const value = params.get(name) ?? '';

        return resolvePeriodDraft('date', value, value) === null ? fallback[name] : value;
    };
    const [from, to] = [date('from'), date('to')];

    return from <= to ? { from, to } : { from: to, to: from };
}

export const periodSearch = ({ from, to }: Period): string => `?${new URLSearchParams({ from, to }).toString()}`;

/** «Операции ДДС» этого счёта за тот же период. */
export function operationsHref(accountId: string, { from, to }: Period): string {
    return `/finance/cash-transactions/?${new URLSearchParams({ dateFrom: from, dateTo: to, accountId }).toString()}`;
}

export interface GapNote {
    text: string;
    /** Пересчёт поможет: регистр остатков разошёлся с операциями. */
    recalculable: boolean;
}

/** Почему строка не сходится. */
export function gapNote({ reason, amount, opening_date }: AccountGap, currency: string): GapNote {
    const sum = `${formatDecimal(amount, 2)} ${currencySymbol(currency)}`;
    const date = formatDateRu(opening_date ?? '');
    switch (reason) {
        case 'initial_balance':
            return { text: `Начальный остаток ${sum} введён ${date}`, recalculable: false };
        case 'before_opening':
            return { text: `Операции до ${date} в остаток не входят: в этот день введён начальный остаток`, recalculable: false };
        default:
            return { text: `Не сходится с операциями на ${sum}`, recalculable: true };
    }
}

/**
 * Что предложить в окне пересчёта: с `recalcFrom` (закрытый период или начало года) по конец отчёта.
 * `cover` — исправить строку отчёта: начало не позже начала отчёта. Так же, если `recalcFrom` позже его конца.
 */
export function recalcPeriod(period: Period, recalcFrom: string, cover: boolean): Period {
    const from = (cover || recalcFrom > period.to) && period.from < recalcFrom ? period.from : recalcFrom;

    return { from, to: period.to };
}

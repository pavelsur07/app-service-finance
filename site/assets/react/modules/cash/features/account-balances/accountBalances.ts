import { operationsPage } from './accountBalances.api';
import { buildPeriodPresets } from '@/react/shared/period/periodPresets';
import type { PeriodPreset } from '@/react/shared/period/periodPresets';
import type { Daily } from './accountBalances.types';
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
    return `${operationsPage}?${new URLSearchParams({ dateFrom: from, dateTo: to, accountId }).toString()}`;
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

export function presets(today: string): PeriodPreset[] {
    return [
        ...buildPeriodPresets(new Date(today + 'T12:00:00')).slice(3),
        { label: 'С начала года', from: today.slice(0, 4) + '-01-01', to: today },
    ];
}
export interface Selection {
    currency: string;
    show: boolean;
}
export function selection(search: string): Selection {
    const params = new URLSearchParams(search);
    return { currency: params.get('currency') ?? '', show: params.get('show') === '1' };
}
export function queryFor(period: Period, choice: Selection): string {
    const params = new URLSearchParams(periodSearch(period));
    if (choice.currency) params.set('currency', choice.currency);
    if (choice.show) params.set('show', '1');
    return '?' + params.toString();
}
type Day = Daily['days'][number];
interface Series {
    path: string;
    safe: number | null;
    min: Day;
    max: Day;
    minX: number;
    minY: number;
}
/** Числа используются только для экранных координат. Подписи берутся из регистра. */
export function series(days: Day[], minimum: string): Series | null {
    const first = days[0],
        last = days[days.length - 1];
    if (!first || !last) return null;
    const cents = (value: string): bigint => BigInt(value.replace('.', ''));
    const min = days.reduce((a, b) => (cents(a.closing) <= cents(b.closing) ? a : b));
    const max = days.reduce((a, b) => (cents(a.closing) >= cents(b.closing) ? a : b));
    const limit = cents(minimum);
    const low = limit > 0n && limit < cents(min.closing) ? limit : cents(min.closing);
    const high = limit > cents(max.closing) && limit > 0n ? limit : cents(max.closing);
    const start = Date.parse(first.date),
        duration = Date.parse(last.date) - start;
    const x = (day: Day): number => (duration ? 6 + (368 * (Date.parse(day.date) - start)) / duration : 190);
    const y = (v: string): number => (high === low ? 60 : 110 - (100 * Number(cents(v) - low)) / Number(high - low));
    return {
        min,
        max,
        minX: x(min),
        minY: y(min.closing),
        safe: limit > 0n ? y(minimum) : null,
        path: days.map((day, i) => (i ? 'L' : 'M') + x(day).toFixed(2) + ' ' + y(day.closing).toFixed(2)).join(' '),
    };
}

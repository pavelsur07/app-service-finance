import { currencySymbol, formatDecimal } from '@/react/shared/format/amount';
import { readFilters, toSearch, without } from '../transactions-list/filters';
import type { Filters } from '../transactions-list/filters';
import type { QueuePage, QueueRow, QueueSubgroup, Total } from './queue.types';

export const BATCH_LIMIT = 500;
export const PAGE_SIZE = 50;
export const TABS = [
    { id: 'open', label: 'Все без статьи' },
    { id: 'suggested', label: 'Есть предложение' },
    { id: 'choice', label: 'Нужен выбор' },
    { id: 'unavailable', label: 'Недоступны' },
] as const;

export type Tab = (typeof TABS)[number]['id'];
export type View = 'groups' | 'rows';

export interface QueueState {
    filters: Filters;
    tab: Tab;
    view: View;
    page: number;
}

/** Выбор живёт между страницами очереди, поэтому помнит суммы сам. */
export type Selection = ReadonlyMap<string, QueueRow>;

export function readQueue(search: string): QueueState {
    const params = new URLSearchParams(search);
    const { filters, page } = readFilters(search);
    const tab = TABS.find((item) => item.id === params.get('tab'))?.id ?? 'open';

    // Очередь сама про операции без статьи: фильтры по статье из реестра здесь ничего не значат.
    return { filters: without(filters, ['categoryId', 'includeChildren', 'onlyUnallocated', 'sort', 'dir']), tab, view: params.get('view') === 'rows' ? 'rows' : 'groups', page };
}

export function queueSearch({ filters, tab, view, page }: QueueState): string {
    const params = new URLSearchParams(toSearch(filters, page));
    if (tab !== 'open') params.set('tab', tab);
    if (view !== 'groups') params.set('view', view);
    const query = params.toString();

    return query === '' ? '' : `?${query}`;
}

export function queueUrl(state: QueueState, limit = PAGE_SIZE, group?: string): string {
    const params = new URLSearchParams(toSearch(state.filters, state.page));
    params.set('tab', state.tab);
    params.set('view', group === undefined ? state.view : 'rows');
    params.set('limit', String(limit));
    if (group !== undefined) params.set('group', group);

    return `/api/cash/assignment-queue?${params.toString()}`;
}

export const isSelectable = (row: Pick<QueueRow, 'status'>): boolean => row.status === 'suggested' || row.status === 'unassigned';

export function tabCounts(summary: QueuePage['summary']): Record<Tab, number> {
    const count = (status: string): number => summary.statuses.find((item) => item.status === status)?.count ?? 0;

    return {
        open: summary.open_count,
        suggested: count('suggested') - summary.conflicts,
        choice: count('unassigned') + summary.conflicts,
        unavailable: count('locked') + count('parts') + count('document'),
    };
}

/** Суммы по валюте и направлению: разные валюты и направления не складываются. */
export function totalsOf(rows: Iterable<Pick<QueueRow, 'currency' | 'direction' | 'open_amount'>>): Total[] {
    const units = new Map<string, { row: Pick<QueueRow, 'currency' | 'direction'>; count: number; cents: bigint }>();
    for (const row of rows) {
        const key = row.currency + row.direction;
        const total = units.get(key) ?? { row, count: 0, cents: 0n };
        units.set(key, { row, count: total.count + 1, cents: total.cents + BigInt(row.open_amount.replace('.', '')) });
    }

    return [...units.values()].map(({ row, count, cents }) => {
        const digits = cents.toString().padStart(3, '0');

        return { currency: row.currency, direction: row.direction, count, amount: `${digits.slice(0, -2)}.${digits.slice(-2)}` };
    });
}

/** «−25 000 ₽ · +500 $»: копейки только если они есть. */
export function totalsText(totals: readonly Total[]): string {
    return totals
        .map((t) => `${t.direction === 'INFLOW' ? '+' : '−'}${formatDecimal(t.amount, t.amount.endsWith('.00') ? 0 : 2)} ${currencySymbol(t.currency)}`)
        .join(' · ');
}

/** Направление выбранных: одно — дерево статей сужается до подходящих, разные — нет. */
export function selectionFlow(selection: Selection): 'in' | 'out' | null {
    const directions = new Set([...selection.values()].map((row) => row.direction));
    if (directions.size !== 1) return null;

    return directions.has('INFLOW') ? 'in' : 'out';
}

/** Статьи, предложенные выбранным операциям, частые — первыми. */
export function suggestedCategories(selection: Selection): { id: string; name: string }[] {
    const found = new Map<string, { name: string; count: number }>();
    for (const row of selection.values()) {
        for (const id of new Set(row.suggestions.map((s) => s.category_id))) {
            const name = row.suggestions.find((s) => s.category_id === id)?.category_name ?? '';
            found.set(id, { name, count: (found.get(id)?.count ?? 0) + 1 });
        }
    }

    return [...found].sort(([, a], [, b]) => b.count - a.count).map(([id, { name }]) => ({ id, name }));
}

/** Причины исключения с числом операций: одинаковые — одной строкой. */
export function countReasons(messages: Iterable<string>): { message: string; count: number }[] {
    const counts = new Map<string, number>();
    for (const message of messages) counts.set(message, (counts.get(message) ?? 0) + 1);

    return [...counts].map(([message, count]) => ({ message, count }));
}

/** Выбор после отметки строк; null — больше предела, выбор остаётся прежним. */
export function toggled(selection: Selection, rows: readonly QueueRow[], checked: boolean): Selection | null {
    const next = new Map(selection);
    for (const row of rows) {
        if (checked) next.set(row.id, row);
        else next.delete(row.id);
    }

    return next.size > BATCH_LIMIT ? null : next;
}

/** Почему группу нельзя выбрать целиком; null — можно. */
export function groupBlock(part: Pick<QueueSubgroup, 'uniform' | 'selectable'>, selected: number): string | null {
    if (part.selectable === 0) return 'Нет доступных операций';
    if (!part.uniform) return 'Нет общего признака — выберите операции по одной';
    if (selected + part.selectable > BATCH_LIMIT) return `За раз — до ${BATCH_LIMIT} операций. Сузьте отбор или снимите часть выбора`;

    return null;
}

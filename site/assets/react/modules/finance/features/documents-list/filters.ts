import { formatDecimal } from '@/react/shared/format/amount';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import type { Choices, DocumentsPage, Tab } from './documents.types';

const FILTER_KEYS = [
    'q', 'dateFrom', 'dateTo', 'direction', 'type', 'status', 'number', 'counterpartyId',
    'projectDirection', 'responsibilityCenter', 'category', 'includeChildren', 'amountFrom', 'amountTo',
] as const;
export type FilterKey = typeof FILTER_KEYS[number];
export type Filters = Partial<Record<FilterKey, string>>;
export interface ListState { filters: Filters; page: number; limit: number }
export const ROUTES: Record<Tab, string> = { index: '/documents/', operations: '/documents/operations', deleted: '/documents/deleted' };
export const LIMITS = [20, 30, 50] as const;
export const EMPTY_CHOICES: Choices = { types: [], statuses: [], projects: [], responsibilityCenters: [], counterparties: [], categories: [] };

function cleanFilters(filters: Filters): Filters {
    const result: Filters = {};
    for (const key of FILTER_KEYS) {
        const value = filters[key]?.trim();
        if (value) result[key] = value;
    }
    if (!result.category || result.includeChildren !== '1') delete result.includeChildren;

    return result;
}

export function readFilters(search: string): ListState {
    const params = new URLSearchParams(search);
    const page = Number(params.get('page'));
    const limit = Number(params.get('limit'));
    const filters = cleanFilters(Object.fromEntries(FILTER_KEYS.map((key) => [key, params.get(key) ?? ''])));

    return { filters, page: Number.isSafeInteger(page) && page > 0 ? page : 1, limit: LIMITS.some((value) => value === limit) ? limit : 20 };
}

export function toSearch(state: ListState): string {
    const params = new URLSearchParams();
    const filters = cleanFilters(state.filters);
    for (const key of FILTER_KEYS) {
        const value = filters[key];
        if (value) params.set(key, value);
    }
    if (state.limit !== 20) params.set('limit', String(state.limit));
    if (state.page > 1) params.set('page', String(state.page));
    const query = params.toString();

    return query ? `?${query}` : '';
}

export function withFilter(state: ListState, patch: Filters): ListState {
    return { ...state, filters: cleanFilters({ ...state.filters, ...patch }), page: 1 };
}

export function tabHref(from: Tab, to: Tab, state: ListState): string {
    return ROUTES[to] + (from !== 'deleted' && to !== 'deleted' ? toSearch({ ...state, page: 1 }) : '');
}

export function normalizedState(data: DocumentsPage, tab: Tab): ListState {
    const filters: Filters = {};
    if (tab === 'deleted') {
        if (data.categoryId) filters.category = data.categoryId;
    } else {
        for (const key of FILTER_KEYS) {
            if (key === 'includeChildren') {
                if (data.filters.includeChildren) filters[key] = '1';
            } else {
                const value = data.filters[key];
                if (value) filters[key] = value;
            }
        }
        if (filters.direction === 'INCOME' || filters.direction === 'EXPENSE') filters.direction = filters.direction.toLowerCase();
    }

    return { filters: cleanFilters(filters), page: data.page, limit: data.limit };
}

export function amountLabel(from?: string, to?: string): string {
    const fmt = (value: string): string => /^-?\d+(\.\d+)?$/.test(value) ? formatDecimal(value, 2) : value;
    if (from && to) return `${fmt(from)} — ${fmt(to)}`;
    if (from) return `от ${fmt(from)}`;
    if (to) return `до ${fmt(to)}`;

    return '';
}

export interface Chip { label: string; keys: FilterKey[] }
export function chipsFor(filters: Filters, choices: Choices): Chip[] {
    const chips: Chip[] = [];
    const push = (label: string, key: FilterKey, title?: string, keys: FilterKey[] = [key]): void => {
        if (filters[key]) chips.push({ label: `${label}: ${title ?? filters[key]}`, keys });
    };
    const unresolved = choices === EMPTY_CHOICES;
    const name = (items: { id: string; label: string }[], id?: string): string => items.find((item) => item.id === id)?.label ?? (unresolved ? '…' : 'не найден');
    push('Поиск', 'q');
    if (filters.dateFrom || filters.dateTo) chips.push({ label: `Период: ${formatDateRu(filters.dateFrom ?? '') || '…'} — ${formatDateRu(filters.dateTo ?? '') || '…'}`, keys: ['dateFrom', 'dateTo'] });
    if (filters.direction) chips.push({ label: filters.direction === 'income' ? 'Доходы' : 'Расходы', keys: ['direction'] });
    push('Тип', 'type', name(choices.types, filters.type));
    push('Проект', 'projectDirection', name(choices.projects, filters.projectDirection));
    push('ЦФО', 'responsibilityCenter', name(choices.responsibilityCenters, filters.responsibilityCenter));
    const category = choices.categories.find((item) => item.id === filters.category)?.name ?? (unresolved ? '…' : 'не найдена');
    push('Статья', 'category', `${category}${filters.includeChildren ? ' и вложенные' : ''}`, ['category', 'includeChildren']);
    push('Контрагент', 'counterpartyId', name(choices.counterparties, filters.counterpartyId));
    if (filters.amountFrom || filters.amountTo) chips.push({ label: `Сумма: ${amountLabel(filters.amountFrom, filters.amountTo)}`, keys: ['amountFrom', 'amountTo'] });
    push('Статус', 'status', name(choices.statuses, filters.status));
    push('Номер', 'number');

    return chips;
}

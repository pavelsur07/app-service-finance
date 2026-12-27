import { formatDecimal } from '@/react/shared/format/amount';
import type { components } from '@/api/schema';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import type { Option } from './deals.types';

/** Параметры адреса — те же имена, что у прежней страницы и `GET /api/deals`. */
export const FILTER_KEYS = ['dateFrom', 'dateTo', 'status', 'channel', 'q', 'sort', 'dir'] as const;

export type FilterKey = (typeof FILTER_KEYS)[number];
export type Filters = Partial<Record<FilterKey, string>>;

export interface ListState {
    filters: Filters;
    page: number;
}

export interface AppliedChip {
    label: string;
    keys: FilterKey[];
}

export function readState(search: string): ListState {
    const params = new URLSearchParams(search);
    const filters: Filters = {};
    for (const key of FILTER_KEYS) {
        const value = params.get(key)?.trim();
        if (key === 'sort' && !['date', 'amount', 'margin'].includes(value ?? '')) continue;
        if (key === 'dir' && value !== 'asc' && value !== 'desc') continue;
        if (value) {
            filters[key] = value;
        }
    }
    const page = Number.parseInt(params.get('page') ?? '', 10);

    return { filters, page: Number.isFinite(page) && page > 0 ? page : 1 };
}

/** Адрес из состояния: ключи в порядке FILTER_KEYS, первая страница не пишется. */
export function toSearch({ filters, page }: ListState): string {
    const params = new URLSearchParams();
    for (const key of FILTER_KEYS) {
        const value = filters[key];
        if (value) {
            params.set(key, value);
        }
    }
    if (page > 1) {
        params.set('page', String(page));
    }
    const query = params.toString();

    return query === '' ? '' : `?${query}`;
}

/** Новые фильтры: пустое значение снимает ключ. */
export function withFilter(filters: Filters, patch: Filters): Filters {
    const merged: Filters = { ...filters, ...patch };

    return Object.fromEntries(Object.entries(merged).filter(([, value]) => value));
}

export function optionLabel(options: readonly Option[], id: string): string {
    return options.find((option) => option.id === id)?.label ?? id;
}

export function appliedChips(filters: Filters, statuses: readonly Option[], channels: readonly Option[]): AppliedChip[] {
    const chips: AppliedChip[] = [];
    const { dateFrom, dateTo, status, channel } = filters;
    if (dateFrom || dateTo) {
        chips.push({
            label: `Период: ${dateFrom ? formatDateRu(dateFrom) : '…'} — ${dateTo ? formatDateRu(dateTo) : '…'}`,
            keys: ['dateFrom', 'dateTo'],
        });
    }
    if (status) {
        chips.push({ label: `Статус: ${optionLabel(statuses, status)}`, keys: ['status'] });
    }
    if (channel) {
        chips.push({ label: `Канал: ${optionLabel(channels, channel)}`, keys: ['channel'] });
    }

    return chips;
}

export type Group = components['schemas']['FinancialsRequest']['groupBy'];

export function registryUrl(filters: string, page: number, group: Group, bucket?: string): string {
    const params = new URLSearchParams(filters);
    params.set('page', String(page));
    if (group) params.set('groupBy', group);
    if (group && bucket) params.set('bucket', bucket);
    return '/api/deals/financials?' + params.toString();
}

export function marginText(value: string | null): string {
    return value == null ? '—' : formatDecimal(value, 2) + '%';
}

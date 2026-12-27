import { formatDecimal } from '@/react/shared/format/amount';
import { formatDateRu } from '@/react/shared/period/periodPresets';

/** Параметры адреса — те же имена, что у `CashTransactionFilters::fromQuery` и API списка. */
export const FILTER_KEYS = [
    'dateFrom', 'dateTo', 'accountId', 'importSource', 'importId', 'categoryId', 'includeChildren', 'projectIds', 'centerIds',
    'counterpartyId', 'direction', 'currency', 'amountMin', 'amountMax', 'q', 'onlyUnallocated', 'sort', 'dir',
] as const;

export type FilterKey = (typeof FILTER_KEYS)[number];
export type Filters = Partial<Record<FilterKey, string>>;

export interface ListState {
    filters: Filters;
    page: number;
}

export interface NamedRef {
    id: string;
    name: string;
}

export interface CategoryRef extends NamedRef {
    level: number;
    parentId: string | null;
    flow?: 'in' | 'out' | 'both';
}

export interface FilterRefs {
    accounts: readonly NamedRef[];
    categories: readonly CategoryRef[];
    counterpartyName: (id: string) => string | null;
}

export interface AppliedChip {
    label: string;
    keys: FilterKey[];
}

export function readFilters(search: string): ListState {
    const params = new URLSearchParams(search);
    const filters: Filters = {};
    for (const key of FILTER_KEYS) {
        const value = params.get(key)?.trim();
        if (value) {
            // Валюту сервер принимает в любом регистре, API — только заглавными.
            filters[key] = key === 'currency' ? value.toUpperCase() : value;
        }
    }
    const page = Number.parseInt(params.get('page') ?? '', 10);

    return { filters, page: Number.isFinite(page) && page > 0 ? page : 1 };
}

/** Адрес из состояния: ключи в порядке FILTER_KEYS, первая страница не пишется. */
export function toSearch(filters: Filters, page: number): string {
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
    const next: Filters = { ...filters };
    for (const [key, value] of Object.entries(patch) as [FilterKey, string | undefined][]) {
        if (value) {
            next[key] = value;
        } else {
            delete next[key];
        }
    }

    return next;
}

export function without(filters: Filters, keys: readonly FilterKey[]): Filters {
    return withFilter(filters, Object.fromEntries(keys.map((k) => [k, ''])));
}

/** «от 1 000 до 1 500,50»: копейки только если они есть. */
export function amountLabel(min?: string, max?: string): string {
    // Не число из адреса (`1e3`, `abc`) — как есть: остров не падает, API ответит 422 и предложит сброс.
    const fmt = (v: string): string => (/^\d+(\.\d+)?$/.test(v) ? formatDecimal(v, /\.\d*[1-9]/.test(v) ? 2 : 0) : v);

    return [min ? `от ${fmt(min)}` : '', max ? `до ${fmt(max)}` : ''].filter(Boolean).join(' ');
}

const range = (from?: string, to?: string): string => `${from ? formatDateRu(from) : '…'} — ${to ? formatDateRu(to) : '…'}`;

export function periodLabel(filters: Filters): string {
    return range(filters.dateFrom, filters.dateTo);
}

export function appliedChips(f: Filters, refs: FilterRefs): AppliedChip[] {
    const chips: AppliedChip[] = [];
    const nameOf = (list: readonly NamedRef[], id: string): string => list.find((x) => x.id === id)?.name ?? id;
    const count = (ids: string): number => ids.split(',').length;

    if (f.dateFrom || f.dateTo) {
        chips.push({ label: `Период: ${periodLabel(f)}`, keys: ['dateFrom', 'dateTo'] });
    }
    if (f.importSource === 'onec') {
        chips.push({ label: 'Источник: 1С', keys: ['importSource'] });
    }
    if (f.importId) {
        chips.push({ label: 'Одна загрузка', keys: ['importId'] });
    }
    if (f.accountId) {
        chips.push({ label: `Счёт: ${nameOf(refs.accounts, f.accountId)}`, keys: ['accountId'] });
    }
    if (f.categoryId) {
        chips.push({ label: `Статья: ${nameOf(refs.categories, f.categoryId)}${f.includeChildren === '1' ? ' и вложенные' : ''}`, keys: ['categoryId', 'includeChildren'] });
    }
    // Проекты и ЦФО приходят только переходом из отчёта ДДС — уже раскрытым списком.
    if (f.projectIds) {
        chips.push({ label: `Проекты: ${count(f.projectIds)}`, keys: ['projectIds'] });
    }
    if (f.centerIds) {
        chips.push({ label: `ЦФО: ${count(f.centerIds)}`, keys: ['centerIds'] });
    }
    if (f.counterpartyId) {
        chips.push({ label: `Контрагент: ${refs.counterpartyName(f.counterpartyId) ?? f.counterpartyId}`, keys: ['counterpartyId'] });
    }
    if (f.direction) {
        chips.push({ label: f.direction === 'INFLOW' ? 'Приток' : 'Отток', keys: ['direction'] });
    }
    if (f.currency) {
        chips.push({ label: `Валюта: ${f.currency}`, keys: ['currency'] });
    }
    const amount = amountLabel(f.amountMin, f.amountMax);
    if (amount) {
        chips.push({ label: `Сумма: ${amount}`, keys: ['amountMin', 'amountMax'] });
    }
    if (f.q) {
        chips.push({ label: `Поиск: «${f.q}»`, keys: ['q'] });
    }

    if (f.onlyUnallocated === '1') {
        chips.push({ label: 'Не распределено', keys: ['onlyUnallocated'] });
    }

    return chips;
}

export { clip } from '@/react/shared/format/clip';

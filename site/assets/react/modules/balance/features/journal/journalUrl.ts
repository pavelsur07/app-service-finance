import { KINDS } from '../document/documentForm';
import type { Choice, JournalFilters, JournalStatus, JournalUrl } from './journal.types';

export const TABS: readonly { id: JournalStatus; count: 'all' | 'draft' | 'posted'; label: string }[] = [
    { id: '', count: 'all', label: 'Все' },
    { id: 'draft', count: 'draft', label: 'Черновики' },
    { id: 'posted', count: 'posted', label: 'Проведённые' },
];

export const KIND_CHOICES: readonly Choice[] = (['operation', 'correction', 'reversal', 'opening'] as const).map((id) => ({ id, label: KINDS[id] }));

export const SOURCES: readonly Choice[] = [
    { id: 'cash', label: 'Из ДДС' },
    { id: 'other', label: 'Кроме ДДС' },
];

export const NO_FILTERS: JournalFilters = { search: '', from: '', to: '', kind: '', account_id: '', source: '', author_id: '' };

const oneOf = (value: string, choices: readonly { id: string }[]): string => (choices.some(({ id }) => id === value) ? value : '');

/** Незнакомые вид, источник и статус сбрасываются; неверные даты и id остаются — на них отвечает сервер. */
export function readUrl(search: string): JournalUrl {
    const params = new URLSearchParams(search);
    const get = (name: string): string => (params.get(name) ?? '').trim();
    const page = Number(get('page'));

    return {
        status: TABS.find(({ id }) => id === get('status'))?.id ?? '',
        filters: {
            search: get('search'),
            from: get('from'),
            to: get('to'),
            kind: oneOf(get('kind'), KIND_CHOICES),
            account_id: get('account_id'),
            source: oneOf(get('source'), SOURCES),
            author_id: get('author_id'),
        },
        // Страница за концом списка — последняя: её определит сервер.
        page: Number.isInteger(page) && page > 1 ? Math.min(page, Number.MAX_SAFE_INTEGER) : 1,
    };
}

export function toSearch({ status, filters, page }: JournalUrl): string {
    const params = new URLSearchParams(Object.entries({ ...filters, status, page: page > 1 ? String(page) : '' }).filter(([, value]) => value !== ''));

    return params.size === 0 ? '' : `?${params.toString()}`;
}

export const hasFilters = (filters: JournalFilters): boolean => Object.values(filters).some((value) => value !== '');

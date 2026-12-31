import { query } from '../common/query';
import type { CardFilters, CardPageProps, CardUrl, Direction } from './card.types';

export const DIRECTIONS: readonly { id: Direction; count: 'all' | 'increase' | 'decrease'; label: string }[] = [
    { id: '', count: 'all', label: 'Все' },
    { id: 'increase', count: 'increase', label: 'Увеличение' },
    { id: 'decrease', count: 'decrease', label: 'Уменьшение' },
];

export const NO_FILTERS: CardFilters = { search: '', direction: '', account_id: '' };

/** Незнакомые вид и направление сбрасываются; неверные даты и счёт остаются — на них отвечает сервер. */
export function readArticleUrl(search: string): CardUrl {
    const params = new URLSearchParams(search);
    const get = (name: string): string => (params.get(name) ?? '').trim();
    const page = Number(get('page'));

    return {
        from: get('from'),
        to: get('to'),
        view: get('view') === 'accounts' ? 'accounts' : '',
        filters: { search: get('search'), direction: DIRECTIONS.find(({ id }) => id === get('direction'))?.id ?? '', account_id: get('account_id') },
        // Страница за концом списка — последняя: её определит сервер.
        page: Number.isInteger(page) && page > 1 ? Math.min(page, Number.MAX_SAFE_INTEGER) : 1,
    };
}

/** У счёта нет ни списка счетов, ни отбора по счёту. */
export function readAccountUrl(search: string): CardUrl {
    const url = readArticleUrl(search);

    return { ...url, view: '', filters: { ...url.filters, account_id: '' } };
}

const data = ({ from, to, filters, page }: CardUrl): Record<string, string> => ({ from, to, ...filters, page: page > 1 ? String(page) : '' });

export const toSearch = (url: CardUrl): string => query({ ...data(url), view: url.view });

export const apiUrl = ({ kind, id }: CardPageProps, url: CardUrl): string => `/api/balance/${kind}/${encodeURIComponent(id)}/card${query(data(url))}`;

export const hasFilters = (filters: CardFilters): boolean => Object.values(filters).some((value) => value !== '');

import { TYPES } from './counterparties.types';

/** Отбор списка; в адресе — параметры прежней страницы: q, type, show_archived, page, limit. */
export interface ListState {
    q: string;
    type: string;
    archived: boolean;
    page: number;
    limit: number;
}

const PER_PAGE = 50;
const MAX_PER_PAGE = 200;
export const EMPTY: ListState = { q: '', type: '', archived: false, page: 1, limit: PER_PAGE };

function positive(value: string | null, fallback: number, max = Number.MAX_SAFE_INTEGER): number {
    const number = /^\d+$/.test(value ?? '') ? Number(value) : 0;

    return number >= 1 && number <= max ? number : fallback;
}

/** Состояние из адреса; неверные значения заменяются обычными. */
export function readState(search: string): ListState {
    const params = new URLSearchParams(search);
    const type = params.get('type') ?? '';

    return {
        q: (params.get('q') ?? '').trim().slice(0, 255),
        type: TYPES.some((item) => item.value === type) ? type : '',
        archived: ['1', 'true', 'on', 'yes'].includes(params.get('show_archived') ?? ''),
        page: positive(params.get('page'), 1, 1_000_000),
        limit: positive(params.get('limit'), PER_PAGE, MAX_PER_PAGE),
    };
}

export function toSearch(state: ListState): string {
    const params = new URLSearchParams();
    if (state.q !== '') params.set('q', state.q);
    if (state.type !== '') params.set('type', state.type);
    if (state.archived) params.set('show_archived', '1');
    if (state.limit !== PER_PAGE) params.set('limit', String(state.limit));
    if (state.page > 1) params.set('page', String(state.page));
    const query = params.toString();

    return query === '' ? '' : `?${query}`;
}

/** Новый отбор — с первой страницы. */
export const withFilter = (state: ListState, patch: Partial<Pick<ListState, 'q' | 'type' | 'archived'>>): ListState => ({ ...state, ...patch, page: 1 });

export interface Chip {
    label: string;
    without: ListState;
}

export function chipsFor(state: ListState): Chip[] {
    const chips: Chip[] = [];
    if (state.q !== '') chips.push({ label: `Поиск: «${state.q}»`, without: withFilter(state, { q: '' }) });
    if (state.type !== '') chips.push({ label: `Тип: ${TYPES.find((item) => item.value === state.type)?.short ?? ''}`, without: withFilter(state, { type: '' }) });
    if (state.archived) chips.push({ label: 'С архивом', without: withFilter(state, { archived: false }) });

    return chips;
}

/** Список сужен: пустой результат — «Ничего не найдено». Архив список расширяет, а не сужает. */
export const isNarrowed = (state: ListState): boolean => state.q !== '' || state.type !== '';

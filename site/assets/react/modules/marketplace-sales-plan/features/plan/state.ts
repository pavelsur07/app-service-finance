import { queryList } from '@/react/shared/lib/queryList';
import { toDateStr } from '@/react/shared/period/periodPresets';
import type { ProductState } from '../../shared/filters';

/** Состояние экрана = параметры адреса страницы; имена — как у API и прежней Twig-страницы. */
export interface PlanState extends ProductState {
    /** ГГГГ-ММ; пусто — текущий месяц. */
    month: string;
    page: number;
    /** Листинг открытой боковой панели; пусто — закрыта. */
    edit: string;
}

export function readState(search: string): PlanState {
    const params = new URLSearchParams(search);
    const text = (key: string): string => params.get(key)?.trim() ?? '';
    const page = Number.parseInt(text('page'), 10);
    const month = text('month');

    return {
        month: /^\d{4}-(0[1-9]|1[0-2])$/.test(month) ? month : '',
        channel: text('channel'),
        q: text('q'),
        tags: queryList(params, 'tags'),
        page: Number.isFinite(page) && page > 0 ? page : 1,
        edit: text('edit'),
    };
}

/** Строка запроса (`?…` или пусто): значения по умолчанию в адрес не пишутся. */
export function toSearch(state: PlanState): string {
    const params = new URLSearchParams();
    for (const key of ['month', 'channel', 'q'] as const) {
        if (state[key] !== '') {
            params.set(key, state[key]);
        }
    }
    state.tags.forEach((id) => params.append('tags[]', id));
    if (state.page > 1) {
        params.set('page', String(state.page));
    }
    if (state.edit !== '') {
        params.set('edit', state.edit);
    }
    const query = params.toString();

    return query === '' ? '' : `?${query}`;
}

/** Запрос к API: месяц и компания страницы — всегда явно; панель на таблицу не влияет. */
export function apiSearch(state: PlanState, month: string, companyId: string): string {
    return `${toSearch({ ...state, month, edit: '' })}&company=${encodeURIComponent(companyId)}`;
}

export function shiftMonth(month: string, delta: number): string {
    return toDateStr(new Date(Number(month.slice(0, 4)), Number(month.slice(5, 7)) - 1 + delta, 1)).slice(0, 7);
}

/** Файл плана — листинг × день месяца; сверх предела сервер отказывает. */
export function exportTooLarge(listings: number, month: string, maxRows: number): boolean {
    return listings * Number(monthRange(month).to.slice(8)) > maxRows;
}

/** Границы месяца для фильтра периода. */
export function monthRange(month: string): { from: string; to: string } {
    return { from: `${month}-01`, to: toDateStr(new Date(Number(month.slice(0, 4)), Number(month.slice(5, 7)), 0)) };
}

import { queryList } from '@/react/shared/lib/queryList';
import { toDateStr } from '@/react/shared/period/periodPresets';
import type { SortDir } from '@/react/shared/ui/sort';
import { productChips } from '../../shared/filters';
import type { Chip, ProductState } from '../../shared/filters';
import type { SalesPlanPageProps } from '../../shared/types';
import { SORTS } from './columns';
import type { Sort } from './columns';

export const VIEWS = [{ id: 'dynamics', label: 'Динамика' }, { id: 'listings', label: 'Товары' }] as const;
export const STEPS = [{ id: 'day', label: 'Дни' }, { id: 'week', label: 'Недели' }, { id: 'month', label: 'Месяцы' }] as const;
export type View = (typeof VIEWS)[number]['id'];
export type Step = (typeof STEPS)[number]['id'];

/** Состояние экрана = параметры адреса страницы; имена — как у API и прежней Twig-страницы. */
export interface ReportState extends ProductState {
    /** Пусто — период по умолчанию. */
    from: string;
    to: string;
    view: View;
    step: Step;
    /** `канал:SKU`. */
    skus: string[];
    sort: Sort;
    dir: SortDir;
    page: number;
}

export interface Period {
    from: string;
    to: string;
}

/** Незнакомые вид, шаг и сортировка — по умолчанию; даты проверяет сервер. */
export function readState(search: string): ReportState {
    const params = new URLSearchParams(search);
    const text = (key: string): string => params.get(key)?.trim() ?? '';
    const page = Number.parseInt(text('page'), 10);

    return {
        from: text('from'),
        to: text('to'),
        view: VIEWS.find(({ id }) => id === text('view'))?.id ?? 'dynamics',
        step: STEPS.find(({ id }) => id === text('step'))?.id ?? 'day',
        channel: text('channel'),
        q: text('q'),
        tags: queryList(params, 'tags'),
        skus: queryList(params, 'skus'),
        sort: SORTS.find((sort) => sort === text('sort')) ?? 'plan_qty',
        dir: text('dir') === 'asc' ? 'asc' : 'desc',
        page: Number.isFinite(page) && page > 0 ? page : 1,
    };
}

/** Строка запроса (`?…` или пусто): значения по умолчанию в адрес не пишутся. */
export function toSearch(state: ReportState): string {
    const params = new URLSearchParams();
    const set = (key: string, value: string, byDefault = ''): void => {
        if (value !== byDefault) {
            params.set(key, value);
        }
    };
    set('from', state.from);
    set('to', state.to);
    set('view', state.view, 'dynamics');
    set('step', state.step, 'day');
    set('channel', state.channel);
    set('q', state.q);
    state.tags.forEach((id) => params.append('tags[]', id));
    state.skus.forEach((sku) => params.append('skus[]', sku));
    set('sort', state.sort, 'plan_qty');
    set('dir', state.dir, 'desc');
    set('page', String(state.page), '1');
    const query = params.toString();

    return query === '' ? '' : `?${query}`;
}

/** Период запроса, как у сервера: только начало — по конец его месяца. */
export function periodOf({ from, to }: Period, defaults: Period): Period {
    if (to !== '' || from === '') {
        return { from: from || defaults.from, to: to || defaults.to };
    }
    const month = /^(\d{4})-(\d{2})-\d{2}$/.exec(from);

    return { from, to: month === null ? defaults.to : toDateStr(new Date(Number(month[1]), Number(month[2]), 0)) };
}

/**
 * Запрос к API: период всегда явный — тот, что показан в фильтре. Компания страницы — в каждом
 * запросе: если активную сменили в другой вкладке, сервер ответит 409, а не чужим отчётом.
 */
export function apiSearch(state: ReportState, period: Period, companyId: string): string {
    return `${toSearch({ ...state, ...period })}&company=${encodeURIComponent(companyId)}`;
}

/** «Применено»: вид, шаг и период видны на своих кнопках и сюда не попадают. */
export function appliedChips(state: ReportState, page: Pick<SalesPlanPageProps, 'channelLabels' | 'tags'>): Chip<ReportState>[] {
    const chips: Chip<ReportState>[] = [...productChips(state, page)];
    if (state.skus.length > 0) {
        chips.push({ label: `SKU: ${state.skus.length}`, clear: { skus: [] } });
    }

    return chips;
}

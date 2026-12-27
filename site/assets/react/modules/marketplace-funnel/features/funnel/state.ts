import { clip } from '@/react/shared/format/clip';
import type { SortDir } from '@/react/shared/ui/sort';
import type { FunnelLabels, FunnelSort } from './funnel.types';
import { DEFAULT_SORT, STAGES } from './stages';

const DEFAULT_SOURCE = 'total';

/** Состояние экрана = параметры адреса страницы; имена — как у API и прежней Twig-страницы. */
export interface FunnelState {
    /** Пусто — период по умолчанию. */
    from: string;
    to: string;
    channel: string;
    source: string;
    q: string;
    sort: FunnelSort;
    dir: SortDir;
    page: number;
}

export interface Period {
    from: string;
    to: string;
}

/** Неизвестная сортировка — по умолчанию, как на прежней странице. */
export function readState(search: string): FunnelState {
    const params = new URLSearchParams(search);
    const text = (key: string): string => params.get(key)?.trim() ?? '';
    const page = Number.parseInt(text('page'), 10);

    return {
        from: text('from'),
        to: text('to'),
        channel: text('channel'),
        source: text('source') || DEFAULT_SOURCE,
        q: text('q'),
        sort: STAGES.find((stage) => stage.sort === text('sort'))?.sort ?? DEFAULT_SORT,
        dir: text('dir') === 'asc' ? 'asc' : 'desc',
        page: Number.isFinite(page) && page > 0 ? page : 1,
    };
}

/** Строка запроса (`?…` или пусто): значения по умолчанию в адрес не пишутся. */
export function toSearch(state: FunnelState): string {
    const params = new URLSearchParams();
    const set = (key: string, value: string, byDefault = ''): void => {
        if (value !== byDefault) {
            params.set(key, value);
        }
    };
    set('from', state.from);
    set('to', state.to);
    set('channel', state.channel);
    set('source', state.source, DEFAULT_SOURCE);
    set('q', state.q);
    set('sort', state.sort, DEFAULT_SORT);
    set('dir', state.dir, 'desc');
    set('page', String(state.page), '1');
    const query = params.toString();

    return query === '' ? '' : `?${query}`;
}

/**
 * Запрос к API: период всегда явный — тот, что показан в фильтре. Компания страницы — в каждом
 * запросе: если активную сменили в другой вкладке, сервер ответит 409, а не чужим отчётом.
 */
export function apiSearch(state: FunnelState, period: Period, companyId: string): string {
    return `${toSearch({ ...state, ...period })}&company=${encodeURIComponent(companyId)}`;
}

/** xlsx — весь отбор, без страницы. */
export function exportSearch(state: FunnelState, period: Period, companyId: string): string {
    return apiSearch({ ...state, page: 1 }, period, companyId);
}

export interface Chip {
    label: string;
    /** Что вернуть в состояние, чтобы снять фильтр. */
    clear: Partial<FunnelState>;
}

/** «Применено»: период виден на своей кнопке и сюда не попадает. */
export function appliedChips(state: FunnelState, { channelLabels, sourceLabels }: FunnelLabels): Chip[] {
    const chips: Chip[] = [];
    if (state.q !== '') {
        chips.push({ label: `Поиск: ${clip(state.q)}`, clear: { q: '' } });
    }
    if (state.channel !== '') {
        chips.push({ label: `Маркетплейс: ${channelLabels[state.channel] ?? state.channel}`, clear: { channel: '' } });
    }
    if (state.source !== DEFAULT_SOURCE) {
        chips.push({ label: `Источник: ${sourceLabels[state.source] ?? state.source}`, clear: { source: DEFAULT_SOURCE } });
    }

    return chips;
}

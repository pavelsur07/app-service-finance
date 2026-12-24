import type { PickerItem } from '@/react/shared/filters/ListPicker';
import { clip } from '@/react/shared/format/clip';
import type { ConnectionLabels } from './sku-economics.types';
import type { SortDir } from '@/react/shared/ui/sort';
import { columnsFor, DEFAULT_SORT, isSortId } from './columns';
import type { SortId } from './columns';
import type { NamedRef } from './sku-economics.types';

export type GroupBy = '' | 'category' | 'tag';

/** Состояние отчёта = параметры адреса страницы; имена — как у API и прежней Twig-страницы. */
export interface ReportState {
    /** Пусто — период по умолчанию. */
    from: string;
    to: string;
    q: string;
    channel: string;
    connection: string;
    /** id категорий и/или `none` — без категории. */
    category: string[];
    tags: string[];
    /** Листинг несёт все выбранные теги сразу (`tags_mode=all`). */
    tagsAll: boolean;
    group: GroupBy;
    /** Затраты без товара разнесены на товары; `alloc=0` — нет. */
    alloc: boolean;
    /** Управленческий вид: самовыкупы вынесены из продаж в продвижение; `self_buyouts=0` — как в отчёте МП. */
    selfBuyouts: boolean;
    sort: SortId;
    dir: SortDir;
    page: number;
    /** Строк на странице; пусто — 50. */
    limit: string;
}

export interface Period {
    from: string;
    to: string;
}

/** `name[]=`, `name[0]=` (ссылки Twig) и скаляр `name=` (старые ссылки) — список без пустых и повторов. */
function list(params: URLSearchParams, name: string): string[] {
    const key = new RegExp(`^${name}(\\[\\d*\\])?$`);
    const values: string[] = [];
    params.forEach((value, param) => {
        if (key.test(param) && value !== '' && !values.includes(value)) {
            values.push(value);
        }
    });

    return values;
}

const allocatedSorts = new Set<SortId>(columnsFor(true).filter((column) => column.allocatedOnly).map((column) => column.id));
const selfBuyoutSorts = new Set<SortId>(columnsFor(true).filter((column) => column.selfBuyoutOnly).map((column) => column.id));

/** При отключении разнесения или самовыкупов скрытая колонка не должна определять порядок строк и xlsx. */
export function withAvailableSort(state: ReportState): ReportState {
    const hidden = (!state.alloc && allocatedSorts.has(state.sort)) || (!state.selfBuyouts && selfBuyoutSorts.has(state.sort));

    return hidden ? { ...state, sort: DEFAULT_SORT, dir: 'desc' } : state;
}

/** Неизвестные сортировка и группировка — по умолчанию, как на прежней странице. */
export function readState(search: string): ReportState {
    const params = new URLSearchParams(search);
    const text = (key: string): string => params.get(key)?.trim() ?? '';
    const sort = params.get('sort');
    const group = params.get('group');
    const page = Number.parseInt(params.get('page') ?? '', 10);

    return withAvailableSort({
        from: text('from'),
        to: text('to'),
        q: text('q'),
        channel: text('channel'),
        connection: text('connection'),
        category: list(params, 'category'),
        tags: list(params, 'tags'),
        tagsAll: params.get('tags_mode') === 'all',
        group: group === 'category' || group === 'tag' ? group : '',
        alloc: params.get('alloc') !== '0',
        selfBuyouts: params.get('self_buyouts') !== '0',
        sort: isSortId(sort) ? sort : DEFAULT_SORT,
        dir: params.get('dir') === 'asc' ? 'asc' : 'desc',
        page: Number.isFinite(page) && page > 0 ? page : 1,
        limit: text('limit'),
    });
}

/** Строка запроса (`?…` или пусто): значения по умолчанию в адрес не пишутся. */
export function toSearch(state: ReportState): string {
    const params = new URLSearchParams();
    const set = (key: string, value: string): void => {
        if (value !== '') {
            params.set(key, value);
        }
    };
    set('from', state.from);
    set('to', state.to);
    set('q', state.q);
    set('channel', state.channel);
    set('connection', state.connection);
    state.category.forEach((id) => params.append('category[]', id));
    state.tags.forEach((id) => params.append('tags[]', id));
    if (state.tagsAll && state.tags.length > 0) {
        params.set('tags_mode', 'all');
    }
    set('group', state.group);
    if (!state.alloc) {
        params.set('alloc', '0');
    }
    if (!state.selfBuyouts) {
        params.set('self_buyouts', '0');
    }
    if (state.sort !== DEFAULT_SORT) {
        params.set('sort', state.sort);
    }
    if (state.dir === 'asc') {
        params.set('dir', 'asc');
    }
    if (state.page > 1) {
        params.set('page', String(state.page));
    }
    set('limit', state.limit);
    const query = params.toString();

    return query === '' ? '' : `?${query}`;
}

/**
 * Компания страницы — в каждый запрос к API: если активную сменили в другой вкладке,
 * сервер ответит 409, а не отчётом другой компании под прежней шапкой.
 */
const forCompany = (search: string, companyId: string): string => `${search}${search === '' ? '?' : '&'}company=${encodeURIComponent(companyId)}`;

/** Запрос к API: период всегда явный — тот, что показан в фильтре. */
export function apiSearch(state: ReportState, period: Period, companyId: string): string {
    return forCompany(toSearch({ ...state, ...period }), companyId);
}

/** Вид, с которым загружен отчёт: колонки таблицы не опережают данные. Отчёта нет — вид из состояния. */
export function loadedView(dataUrl: string | null, state: ReportState): { allocated: boolean; selfBuyouts: boolean } {
    const view = dataUrl === null ? state : readState(dataUrl.slice(dataUrl.indexOf('?')));

    return { allocated: view.alloc, selfBuyouts: view.selfBuyouts };
}

/** xlsx — весь отбор, без страницы. */
export function exportSearch(state: ReportState, period: Period, companyId: string): string {
    return forCompany(toSearch({ ...state, ...period, page: 1, limit: '' }), companyId);
}

/** «Динамика» берёт те же фильтры; сортировки и страниц у неё нет. */
export function dynamicsSearch(state: ReportState): string {
    return toSearch({ ...state, sort: DEFAULT_SORT, dir: 'desc', page: 1, limit: '' });
}

export interface FilterRefs {
    categories: readonly NamedRef[];
    tags: readonly NamedRef[];
    channelLabels: Readonly<Record<string, string>>;
}

/** Подпись пилюли и чипса: название — у одного значения из справочника, иначе число. */
export function categoryLabel(state: ReportState, categories: readonly NamedRef[]): string {
    if (state.category.length === 0) {
        return '';
    }
    const id = state.category[0];
    const name = state.category.length > 1 ? undefined : id === 'none' ? 'Без категории' : categories.find((item) => item.id === id)?.name;

    return name ? `Категория: ${clip(name)}` : `Категории: ${state.category.length}`;
}

export function tagsLabel(state: ReportState, tags: readonly NamedRef[]): string {
    if (state.tags.length === 0) {
        return '';
    }
    const name = state.tags.length > 1 ? undefined : tags.find((item) => item.id === state.tags[0])?.name;

    return `Теги: ${name ? clip(name) : `${state.tagsAll ? 'все ' : ''}${state.tags.length}`}`;
}

export interface Chip {
    label: string;
    /** Что вернуть в состояние, чтобы снять фильтр. */
    clear: Partial<ReportState>;
}

/** Подпись кабинета; пока отчёт не пришёл — многоточие: id в интерфейсе не показывается. */
export function connectionLabel(ref: string, labels: ConnectionLabels): string {
    return labels[ref]?.label ?? '…';
}

const NO_CONNECTION = 'Без подключения';

/** Пункты выбора кабинета: в порядке подписей, при нескольких площадках — заголовками площадок. */
export function connectionItems(connections: readonly string[], labels: ConnectionLabels): PickerItem[] {
    const groupOf = (ref: string): string => labels[ref]?.marketplace ?? NO_CONNECTION;
    // порядок сервера (площадка, подпись; без подключения — в конце), не порядок ключей объекта
    const key = (ref: string): [number, string, string] => [labels[ref]?.marketplace == null ? 1 : 0, groupOf(ref), connectionLabel(ref, labels).toLowerCase()];
    const compare = (a: string, b: string): number => {
        const [x, y] = [key(a), key(b)];
        for (let i = 0; i < x.length; i += 1) {
            if (x[i] !== y[i]) {
                return x[i] < y[i] ? -1 : 1;
            }
        }

        return 0;
    };
    const ordered = [...connections].sort(compare);
    const grouped = new Set(ordered.map(groupOf)).size > 1;
    const items: PickerItem[] = [];
    let group: string | null = null;
    for (const ref of ordered) {
        if (grouped && groupOf(ref) !== group) {
            group = groupOf(ref);
            items.push({ id: `group:${group}`, label: group, selectable: false });
        }
        items.push({ id: ref, label: connectionLabel(ref, labels) });
    }

    return items;
}

/** Есть кабинет с подключением, но без названия магазина — стоит предложить задать названия. */
export function hasUnnamedConnections(connections: readonly string[], labels: ConnectionLabels): boolean {
    return connections.some((ref) => labels[ref] !== undefined && labels[ref].marketplace !== null && !labels[ref].named);
}

/** «Применено»: группировка, разнесение и вид самовыкупов — вид отчёта, а не фильтр, сюда не попадают. */
export function appliedChips(state: ReportState, refs: FilterRefs, labels: ConnectionLabels = {}): Chip[] {
    const chips: Chip[] = [];
    if (state.q !== '') {
        chips.push({ label: `Поиск: ${clip(state.q)}`, clear: { q: '' } });
    }
    if (state.channel !== '') {
        chips.push({ label: `Канал: ${refs.channelLabels[state.channel] ?? state.channel}`, clear: { channel: '' } });
    }
    if (state.connection !== '') {
        chips.push({ label: `Кабинет: ${clip(connectionLabel(state.connection, labels))}`, clear: { connection: '' } });
    }
    const category = categoryLabel(state, refs.categories);
    if (category !== '') {
        chips.push({ label: category, clear: { category: [] } });
    }
    const tags = tagsLabel(state, refs.tags);
    if (tags !== '') {
        chips.push({ label: tags, clear: { tags: [], tagsAll: false } });
    }

    return chips;
}

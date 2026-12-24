import { describe, expect, it } from 'vitest';
import { apiSearch, appliedChips, categoryLabel, connectionItems, dynamicsSearch, exportSearch, hasUnnamedConnections, loadedView, readState, tagsLabel, toSearch } from './state';
import type { ConnectionLabels } from './sku-economics.types';
import type { FilterRefs } from './state';

const refs: FilterRefs = {
    categories: [{ id: 'c1', name: 'Носки' }, { id: 'c2', name: 'Очень длинное название категории листингов' }],
    tags: [{ id: 't1', name: 'Новинки' }, { id: 't2', name: 'Распродажа' }],
    channelLabels: { ozon: 'Ozon', wildberries: 'WB' },
};

const labels: ConnectionLabels = {
    'id-ozon': { label: 'Ozon · 123456', marketplace: 'Ozon', named: false },
    'id-wb': { label: 'WB Казань', marketplace: 'Wildberries', named: true },
    'id-gone': { label: 'Нет подключения · gone', marketplace: null, named: false },
};

describe('кабинеты', () => {
    it('подписи по площадкам, заголовки при нескольких; без подписи — многоточием в конце', () => {
        expect(connectionItems(['id-gone', 'id-wb', 'id-ozon', 'id-new'], labels)).toEqual([
            { id: 'group:Ozon', label: 'Ozon', selectable: false },
            { id: 'id-ozon', label: 'Ozon · 123456' },
            { id: 'group:Wildberries', label: 'Wildberries', selectable: false },
            { id: 'id-wb', label: 'WB Казань' },
            { id: 'group:Без подключения', label: 'Без подключения', selectable: false },
            { id: 'id-gone', label: 'Нет подключения · gone' },
            { id: 'id-new', label: '…' },
        ]);
        expect(connectionItems(['id-wb'], labels)).toEqual([{ id: 'id-wb', label: 'WB Казань' }]);
    });

    it('предлагает задать названия, только если есть подключение без названия', () => {
        expect(hasUnnamedConnections(['id-wb', 'id-ozon'], labels)).toBe(true);
        expect(hasUnnamedConnections(['id-wb', 'id-gone'], labels)).toBe(false);
    });

    it('чипс кабинета — подписью; пока отчёта нет — без id', () => {
        expect(appliedChips(readState('?connection=id-wb'), refs, labels).map((chip) => chip.label)).toEqual(['Кабинет: WB Казань']);
        expect(appliedChips(readState('?connection=0193a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b'), refs).map((chip) => chip.label)).toEqual(['Кабинет: …']);
    });
});

describe('readState', () => {
    it('без разнесения сортировка по скрытым уровням сбрасывается на СМ2', () => {
        for (const id of ['roi', 'full', 'fullPerUnit', 'abcProfit', 'overhead', 'fullPct']) {
            const state = readState(`?alloc=0&sort=${id}&dir=asc`);
            expect([state.sort, state.dir]).toEqual(['md2', 'desc']);
            expect(toSearch(state)).toBe('?alloc=0');
        }
        expect(toSearch(readState('?alloc=0&sort=md2PerUnit&dir=asc'))).toBe('?alloc=0&sort=md2PerUnit&dir=asc');
    });

    it('вид «как в отчёте МП» — self_buyouts=0, сортировка по колонкам самовыкупов сбрасывается', () => {
        expect(toSearch(readState('?self_buyouts=0'))).toBe('?self_buyouts=0');
        expect(toSearch(readState('?self_buyouts=1'))).toBe('');
        expect(toSearch(readState('?sort=selfBuyoutShare'))).toBe('?sort=selfBuyoutShare');
        const state = readState('?self_buyouts=0&sort=selfBuyoutShare&dir=asc');
        expect([state.sort, state.dir, state.selfBuyouts]).toEqual(['md2', 'desc', false]);
        expect(dynamicsSearch(readState('?self_buyouts=0&alloc=0'))).toBe('?alloc=0&self_buyouts=0');
    });

    it('пустой адрес — вид по умолчанию', () => {
        expect(readState('')).toEqual({
            from: '', to: '', q: '', channel: '', connection: '', category: [], tags: [], tagsAll: false,
            group: '', alloc: true, selfBuyouts: true, sort: 'md2', dir: 'desc', page: 1, limit: '',
        });
    });

    it('читает ссылки Twig (`[0]`), `[]` и старый скаляр категории', () => {
        expect(readState('?category=c1').category).toEqual(['c1']);
        expect(readState('?category%5B0%5D=c1&category%5B1%5D=none').category).toEqual(['c1', 'none']);
        expect(readState('?tags[]=t1&tags[]=t2&tags[]=t1&tags[]=').tags).toEqual(['t1', 't2']);
    });

    it('неизвестные сортировка, группировка и страница — по умолчанию', () => {
        const state = readState('?sort=drop&dir=up&group=sku&page=-3&alloc=0&tags_mode=all');
        expect([state.sort, state.dir, state.group, state.page]).toEqual(['md2', 'desc', '', 1]);
        expect([state.alloc, state.tagsAll]).toEqual([false, true]);
    });
});

describe('toSearch', () => {
    it('значения по умолчанию в адрес не пишутся', () => {
        expect(toSearch(readState(''))).toBe('');
        expect(toSearch(readState('?sort=md2&dir=desc&page=1&alloc=1&group='))).toBe('');
    });

    it('адрес → состояние → адрес сохраняет выбор', () => {
        const search = '?from=2026-11-01&to=2026-11-30&q=%D0%BD%D0%BE%D1%81%D0%BA&channel=ozon&connection=shop'
            + '&category%5B%5D=c1&category%5B%5D=none&tags%5B%5D=t1&tags_mode=all&group=tag&alloc=0&sort=commission&dir=asc&page=3&limit=100';
        expect(toSearch(readState(search))).toBe(search);
    });

    it('режим «все теги» без тегов не пишется', () => {
        expect(toSearch(readState('?tags_mode=all'))).toBe('');
    });
});

describe('адреса запросов', () => {
    const state = readState('?q=a&sort=revenue&page=2&limit=100');
    const period = { from: '2026-11-13', to: '2026-12-12' };

    it('API получает явный период и страницу', () => {
        // компания страницы — только в запросах к API, в адрес страницы не попадает
        expect(apiSearch(state, period, 'c-1')).toBe('?from=2026-11-13&to=2026-12-12&q=a&sort=revenue&page=2&limit=100&company=c-1');
        expect(toSearch(state)).not.toContain('company');
    });

    it('xlsx — без страницы, «Динамика» — ещё и без сортировки и периода по умолчанию', () => {
        expect(exportSearch(state, period, 'c-1')).toBe('?from=2026-11-13&to=2026-12-12&q=a&sort=revenue&company=c-1');
        expect(dynamicsSearch(state)).toBe('?q=a');
    });
});

describe('подписи фильтров', () => {
    it('одно значение из справочника — названием, длинное обрезается', () => {
        expect(categoryLabel(readState('?category=c1'), refs.categories)).toBe('Категория: Носки');
        expect(categoryLabel(readState('?category=none'), refs.categories)).toBe('Категория: Без категории');
        expect(categoryLabel(readState('?category=c2'), refs.categories)).toBe('Категория: Очень длинное названи…');
        expect(tagsLabel(readState('?tags[]=t1'), refs.tags)).toBe('Теги: Новинки');
    });

    it('несколько значений и чужой id — числом, режим «все» — словом', () => {
        expect(categoryLabel(readState('?category[]=c1&category[]=none'), refs.categories)).toBe('Категории: 2');
        expect(categoryLabel(readState('?category=чужая'), refs.categories)).toBe('Категории: 1');
        expect(tagsLabel(readState('?tags[]=t1&tags[]=t2&tags_mode=all'), refs.tags)).toBe('Теги: все 2');
        expect(tagsLabel(readState('?tags[]=чужой'), refs.tags)).toBe('Теги: 1');
    });

    it('чипсы — только фильтры; снятие тегов сбрасывает и режим', () => {
        const state = readState('?q=носк&channel=wildberries&connection=shop&category=c1&tags[]=t1&tags_mode=all&group=tag&alloc=0&sort=sku');
        const chips = appliedChips(state, refs);
        expect(chips.map((chip) => chip.label)).toEqual(['Поиск: носк', 'Канал: WB', 'Кабинет: …', 'Категория: Носки', 'Теги: Новинки']);
        expect(chips[4]?.clear).toEqual({ tags: [], tagsAll: false });
        expect(appliedChips(readState('?group=tag&alloc=0&sort=sku'), refs)).toEqual([]);
        // «0» — тоже запрос: условие и плашка не теряются
        expect(appliedChips(readState('?q=0'), refs).map((chip) => chip.label)).toEqual(['Поиск: 0']);
        expect(apiSearch(readState('?q=0'), { from: '2026-11-01', to: '2026-11-30' }, 'c-1')).toContain('q=0');
    });
});

describe('loadedView', () => {
    const period = { from: '2026-12-01', to: '2026-12-24' };

    it('вид таблицы — от адреса загруженного отчёта, а не от нового выбора', () => {
        const loaded = readState('?alloc=0&self_buyouts=0');

        expect(loadedView(`/api/sku${apiSearch(loaded, period, 'c1')}`, readState(''))).toEqual({ allocated: false, selfBuyouts: false });
        expect(loadedView(`/api/sku${apiSearch(readState(''), period, 'c1')}`, loaded)).toEqual({ allocated: true, selfBuyouts: true });
    });

    it('отчёта ещё нет — вид из состояния', () => {
        expect(loadedView(null, readState('?alloc=0'))).toEqual({ allocated: false, selfBuyouts: true });
    });
});

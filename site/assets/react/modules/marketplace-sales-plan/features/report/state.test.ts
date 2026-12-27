import { describe, expect, it } from 'vitest';
import { COLUMNS, GROUPS, SORTS } from './columns';
import { apiSearch, appliedChips, periodOf, readState, toSearch } from './state';

const defaults = { from: '2026-12-01', to: '2026-12-31' };

describe('состояние «РнП» в адресе', () => {
    it('умолчания в адрес не пишутся', () => {
        expect(toSearch(readState(''))).toBe('');
        expect(toSearch(readState('?step=day&view=dynamics&sort=plan_qty&dir=desc&page=1'))).toBe('');
    });

    it('прежние ссылки Twig читаются, списки — в любом виде', () => {
        const state = readState('?from=2025-01-01&to=2025-01-31&view=listings&step=week&skus%5B0%5D=ozon:1&skus%5B1%5D=ozon:2&tags[]=a&sort=fact_qty&dir=asc&page=3');
        expect(state).toMatchObject({ view: 'listings', step: 'week', skus: ['ozon:1', 'ozon:2'], tags: ['a'], sort: 'fact_qty', dir: 'asc', page: 3 });
        expect(readState(toSearch(state))).toEqual(state);
    });

    it('незнакомые значения — по умолчанию', () => {
        expect(readState('?view=x&step=year&sort=name&dir=up&page=-2')).toMatchObject({ view: 'dynamics', step: 'day', sort: 'plan_qty', dir: 'desc', page: 1 });
    });
});

describe('период запроса', () => {
    it('без дат — по умолчанию, только начало — по конец его месяца', () => {
        expect(periodOf({ from: '', to: '' }, defaults)).toEqual(defaults);
        expect(periodOf({ from: '2024-02-10', to: '' }, defaults)).toEqual({ from: '2024-02-10', to: '2024-02-29' });
        expect(periodOf({ from: '', to: '2026-12-10' }, defaults)).toEqual({ from: '2026-12-01', to: '2026-12-10' });
    });

    it('период и компания — в каждом запросе', () => {
        expect(apiSearch(readState('?q=a'), defaults, 'c-1')).toBe('?from=2026-12-01&to=2026-12-31&q=a&company=c-1');
    });
});

describe('«Применено»', () => {
    it('каждый фильтр снимается отдельно', () => {
        const state = readState('?q=кофта&channel=ozon&tags[]=t1&tags[]=t2&skus[]=ozon:1&view=listings');
        const chips = appliedChips(state, { channelLabels: { ozon: 'Ozon' }, tags: [{ id: 't1', name: 'Хит' }] });
        expect(chips.map((chip) => chip.label)).toEqual(['Поиск: кофта', 'Маркетплейс: Ozon', 'Тег: Хит', 'Тег: удалён', 'SKU: 1']);
        expect(chips[2]?.clear).toEqual({ tags: ['t2'] });
    });
});

describe('колонки', () => {
    it('16 колонок в пяти группах, каждая сортировка — ровно у одной', () => {
        expect(GROUPS.map((group) => group.columns.length)).toEqual([4, 4, 2, 3, 3]);
        expect(COLUMNS.flatMap((column) => column.sort ?? [])).toEqual([...SORTS]);
    });
});

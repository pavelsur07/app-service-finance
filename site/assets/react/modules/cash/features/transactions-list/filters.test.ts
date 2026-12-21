import { describe, expect, it } from 'vitest';
import { amountLabel, appliedChips, clip, readFilters, toSearch, withFilter } from './filters';

const NBSP = ' ';

describe('readFilters / toSearch — адрес страницы', () => {
    it('берёт только известные непустые параметры и страницу', () => {
        const state = readFilters('?accountId=a1&q=&foo=bar&page=3&direction=INFLOW');
        expect(state).toEqual({ filters: { accountId: 'a1', direction: 'INFLOW' }, page: 3 });
    });
    it('валюта — заглавными, как принимает API', () => {
        expect(readFilters('?currency=usd').filters).toEqual({ currency: 'USD' });
    });
    it('кривая страница — первая', () => {
        expect(readFilters('?page=-2').page).toBe(1);
        expect(readFilters('?page=abc').page).toBe(1);
    });
    it('первая страница в адрес не пишется', () => {
        expect(toSearch({ q: 'аренда', accountId: 'a1' }, 1)).toBe('?accountId=a1&q=%D0%B0%D1%80%D0%B5%D0%BD%D0%B4%D0%B0');
        expect(toSearch({}, 2)).toBe('?page=2');
        expect(toSearch({}, 1)).toBe('');
    });
});

describe('withFilter', () => {
    it('ставит и снимает ключи, пустое — снимает', () => {
        expect(withFilter({ accountId: 'a1', q: 'x' }, { accountId: '', currency: 'USD' })).toEqual({ q: 'x', currency: 'USD' });
    });
    it('смена статьи снимает «и вложенные»', () => {
        expect(withFilter({ categoryId: 'c1', includeChildren: '1' }, { categoryId: 'c2', includeChildren: '' })).toEqual({ categoryId: 'c2' });
    });
});

describe('amountLabel — копейки только если они есть', () => {
    it.each([
        [undefined, undefined, ''],
        ['1000', undefined, `от 1${NBSP}000`],
        [undefined, '1500.50', `до 1${NBSP}500,50`],
        ['10.00', '20.5', 'от 10 до 20,50'],
        // Не число из адреса — как есть, без исключения (иначе падает весь остров).
        ['1e3', 'abc', 'от 1e3 до abc'],
    ])('%s..%s → %s', (min, max, expected) => {
        expect(amountLabel(min, max)).toBe(expected);
    });
});

describe('appliedChips — «Применено», как в Twig', () => {
    const refs = {
        accounts: [{ id: 'a1', name: 'Сбер' }],
        categories: [{ id: 'c1', name: 'Аренда', level: 1, parentId: null }],
        counterpartyName: (id: string) => (id === 'k1' ? 'ООО Ромашка' : null),
    };

    it('каждый фильтр — своя пилюля со своими ключами', () => {
        const chips = appliedChips({
            dateFrom: '2026-12-01', accountId: 'a1', categoryId: 'c1', includeChildren: '1',
            projectIds: 'p1,p2', counterpartyId: 'k1', direction: 'OUTFLOW', currency: 'USD', amountMin: '5', q: 'кофе',
        }, refs);
        expect(chips).toEqual([
            { label: 'Период: 01.12.2026 — …', keys: ['dateFrom', 'dateTo'] },
            { label: 'Счёт: Сбер', keys: ['accountId'] },
            { label: 'Статья: Аренда и вложенные', keys: ['categoryId', 'includeChildren'] },
            { label: 'Проекты: 2', keys: ['projectIds'] },
            { label: 'Контрагент: ООО Ромашка', keys: ['counterpartyId'] },
            { label: 'Отток', keys: ['direction'] },
            { label: 'Валюта: USD', keys: ['currency'] },
            { label: 'Сумма: от 5', keys: ['amountMin', 'amountMax'] },
            { label: 'Поиск: «кофе»', keys: ['q'] },
        ]);
    });
    it('сохраняет источник 1С при переходе из сверки', () => {
        const { filters } = readFilters('?importSource=onec');
        expect(toSearch(filters, 1)).toBe('?importSource=onec');
        expect(appliedChips(filters, refs)).toEqual([{ label: 'Источник: 1С', keys: ['importSource'] }]);
    });
    it('неизвестный id показывается как есть', () => {
        expect(appliedChips({ accountId: 'zz', centerIds: 'x' }, refs)).toEqual([
            { label: 'Счёт: zz', keys: ['accountId'] },
            { label: 'ЦФО: 1', keys: ['centerIds'] },
        ]);
    });
});

describe('clip', () => {
    it('длинное имя обрезается до 21 знака с многоточием', () => {
        expect(clip('Короткое')).toBe('Короткое');
        expect(clip('Расчётный счёт в Сбербанке')).toBe('Расчётный счёт в Сбер…');
    });
});

describe('Очередь и сортировка', () => {
    it('восстанавливает из адреса сортировку и очередь вместе с переходом из отчёта', () => {
        const query = '?categoryId=a&includeChildren=1&projectIds=p&centerIds=c&onlyUnallocated=1&sort=amount&dir=asc&page=3';
        const state = readFilters(query);
        expect(toSearch(state.filters, state.page)).toBe(query);
        expect(appliedChips({ onlyUnallocated: '1' }, { accounts: [], categories: [], counterpartyName: () => null }))
            .toEqual([{ label: 'Не распределено', keys: ['onlyUnallocated'] }]);
    });
});

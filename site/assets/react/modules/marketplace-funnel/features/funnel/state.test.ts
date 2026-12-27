import { describe, expect, it } from 'vitest';
import { apiSearch, appliedChips, exportSearch, readState, toSearch } from './state';

const period = { from: '2026-11-27', to: '2026-12-26' };

describe('readState / toSearch — адрес страницы', () => {
    it('прежняя ссылка Twig-страницы читается целиком', () => {
        const state = readState('?from=2026-11-01&to=2026-11-10&channel=ozon&source=search&q=%20abc%20&sort=revenue_minor&dir=asc&page=3');
        expect(state).toEqual({ from: '2026-11-01', to: '2026-11-10', channel: 'ozon', source: 'search', q: 'abc', sort: 'revenue_minor', dir: 'asc', page: 3 });
        expect(readState(toSearch(state))).toEqual(state);
    });
    it('значения по умолчанию в адрес не пишутся', () => {
        expect(toSearch(readState(''))).toBe('');
        expect(toSearch(readState('?sort=orders&dir=desc&source=total&page=1&channel=&q='))).toBe('');
    });
    it('неизвестная сортировка и кривая страница — по умолчанию', () => {
        expect(readState('?sort=impressions_search&page=-2')).toEqual(readState(''));
        expect(readState('?page=abc').page).toBe(1);
    });
});

describe('запросы к API', () => {
    it('период всегда явный, компания страницы — в каждом запросе', () => {
        expect(apiSearch(readState('?page=2'), period, 'c1')).toBe('?from=2026-11-27&to=2026-12-26&page=2&company=c1');
    });
    it('файл — весь отбор в том же порядке, без страницы', () => {
        expect(exportSearch(readState('?channel=ozon&dir=asc&page=2'), period, 'c1')).toBe('?from=2026-11-27&to=2026-12-26&channel=ozon&dir=asc&company=c1');
    });
});

describe('appliedChips — «Применено»', () => {
    const labels = { channelLabels: { ozon: 'Ozon' }, sourceLabels: { total: 'Все переходы', search: 'Из поиска (WB)' } };

    it('фильтры без периода и сортировки', () => {
        expect(appliedChips(readState('?from=2026-11-01&channel=ozon&source=search&q=abc&dir=asc'), labels)).toEqual([
            { label: 'Поиск: abc', clear: { q: '' } },
            { label: 'Маркетплейс: Ozon', clear: { channel: '' } },
            { label: 'Источник: Из поиска (WB)', clear: { source: 'total' } },
        ]);
    });
    it('по умолчанию — пусто; неизвестный код — как есть', () => {
        expect(appliedChips(readState(''), labels)).toEqual([]);
        expect(appliedChips(readState('?channel=avito'), labels)).toEqual([{ label: 'Маркетплейс: avito', clear: { channel: '' } }]);
    });
});

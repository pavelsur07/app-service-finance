import { expect, it } from 'vitest';
import { listUrl, registryUrl } from './deals.api';
import { dealHref, saveUrl } from '../common/dealRoutes.api';

it('реестр сохраняет поиск и опускает первую страницу', () => {
    expect(listUrl({ filters: {}, page: 1 })).toBe('/api/deals');
    expect(listUrl({ filters: { q: 'a & b' }, page: 3 })).toBe('/api/deals?q=a+%26+b&page=3');
});

it('различает создание, изменение и открытие сделки', () => {
    expect(saveUrl()).toBe('/api/deals');
    expect(saveUrl('a/b')).toBe('/api/deals/a%2Fb/edit');
    expect(dealHref('a/b')).toBe('/deals/a%2Fb');
});

it('сохраняет применённый период и фильтры при раскрытии и выходе из группы', () => {
    const filters = 'from=2026-02-01&asOf=2026-03-31&filter=loss&rate=0';
    expect(registryUrl(filters, 1, 'manager', 'none')).toBe('/api/deals/financials?' + filters + '&page=1&groupBy=manager&bucket=none');
    expect(registryUrl(filters, 3, 'center')).toBe('/api/deals/financials?' + filters + '&page=3&groupBy=center');
    expect(registryUrl(filters, 1, '')).toBe('/api/deals/financials?' + filters + '&page=1');
});

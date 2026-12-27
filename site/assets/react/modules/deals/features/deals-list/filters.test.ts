import { describe, expect, it } from 'vitest';
import { appliedChips, readState, toSearch, withFilter } from './filters';

const statuses = [{ id: 'draft', label: 'Черновик' }];
const channels = [{ id: 'shop', label: 'Магазин' }];

describe('состояние реестра сделок в адресе', () => {
    it('читает ссылку прежней формы: пустые поля и чужие параметры не фильтруют', () => {
        expect(readState('?dateFrom=2026-11-01&dateTo=&status=draft&channel=&x=1')).toEqual({
            filters: { dateFrom: '2026-11-01', status: 'draft' },
            page: 1,
        });
    });

    it('неверный номер страницы — первая', () => {
        expect(readState('?page=0').page).toBe(1);
        expect(readState('?page=abc').page).toBe(1);
        expect(readState('?page=3').page).toBe(3);
    });

    it('адрес и состояние обратимы, первая страница не пишется', () => {
        const state = { filters: { dateFrom: '2026-11-01', channel: 'shop' }, page: 2 };
        expect(toSearch(state)).toBe('?dateFrom=2026-11-01&channel=shop&page=2');
        expect(readState(toSearch(state))).toEqual(state);
        expect(toSearch({ filters: {}, page: 1 })).toBe('');
    });

    it('пустое значение снимает фильтр', () => {
        expect(withFilter({ status: 'draft', channel: 'shop' }, { status: '' })).toEqual({ channel: 'shop' });
    });
});

describe('«Применено»', () => {
    it('период одной пилюлей, коды — подписями', () => {
        expect(appliedChips({ dateFrom: '2026-11-01', status: 'draft', channel: 'shop' }, statuses, channels)).toEqual([
            { label: 'Период: 01.11.2026 — …', keys: ['dateFrom', 'dateTo'] },
            { label: 'Статус: Черновик', keys: ['status'] },
            { label: 'Канал: Магазин', keys: ['channel'] },
        ]);
    });

    it('неизвестный код из адреса показывается как есть', () => {
        expect(appliedChips({ status: 'foo' }, statuses, channels)[0]?.label).toBe('Статус: foo');
        expect(appliedChips({}, statuses, channels)).toEqual([]);
    });
});

it('сохраняет поиск и сортировку, отбрасывает неизвестный порядок', () => {
    expect(readState('?q=+Еж+&sort=amount&dir=asc').filters).toEqual({ q: 'Еж', sort: 'amount', dir: 'asc' });
    expect(readState('?sort=unknown&dir=unknown').filters).toEqual({});
});

it('сохраняет применённый период и фильтры при раскрытии и выходе из группы', async () => {
    const { registryUrl } = await import('./filters');
    const filters = 'from=2026-02-01&asOf=2026-03-31&filter=loss&rate=0';
    expect(registryUrl(filters, 1, 'manager', 'none')).toBe('/api/deals/financials?' + filters + '&page=1&groupBy=manager&bucket=none');
    expect(registryUrl(filters, 3, 'center')).toBe('/api/deals/financials?' + filters + '&page=3&groupBy=center');
    expect(registryUrl(filters, 1, '')).toBe('/api/deals/financials?' + filters + '&page=1');
});

it('не путает нулевую рентабельность с отсутствием базы расчёта', async () => {
    const { marginText } = await import('./filters');
    expect([null, '0.00', '-20.00'].map(marginText)).toEqual(['—', '0,00%', '−20,00%']);
});

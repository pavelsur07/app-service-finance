import { describe, expect, it } from 'vitest';
import { appliedText, filledText, prefill, saveDaysBody, savedText } from './planEdit';
import { apiSearch, exportTooLarge, monthRange, readState, shiftMonth, toSearch } from './state';

describe('состояние «Плана» в адресе', () => {
    it('прежние ссылки Twig читаются, умолчания в адрес не пишутся', () => {
        const state = readState('?month=2026-12&channel=ozon&q=a&tags%5B0%5D=t1&page=2&edit=l-1&base=2026-11');
        expect(state).toEqual({ month: '2026-12', channel: 'ozon', q: 'a', tags: ['t1'], page: 2, edit: 'l-1' });
        expect(readState(toSearch(state))).toEqual(state);
        expect(toSearch(readState(''))).toBe('');
    });

    it('неверный месяц — текущий', () => {
        expect(readState('?month=2026-13').month).toBe('');
    });

    it('панель не меняет запрос таблицы, месяц и компания — всегда', () => {
        expect(apiSearch(readState('?edit=l-1'), '2026-12', 'c-1')).toBe('?month=2026-12&company=c-1');
    });
});

describe('месяцы', () => {
    it('сдвиг через год и границы', () => {
        expect([shiftMonth('2026-12', 1), shiftMonth('2027-01', -1)]).toEqual(['2027-01', '2026-12']);
        expect(monthRange('2028-02')).toEqual({ from: '2028-02-01', to: '2028-02-29' });
    });
});

describe('файл плана', () => {
    it('предел — строки «листинг × день», как у сервера', () => {
        expect(exportTooLarge(2000, '2026-11', 60_000)).toBe(false);
        expect(exportTooLarge(2000, '2026-12', 60_000)).toBe(true);
    });
});

describe('правка плана', () => {
    const base = { month: '2026-11', label: 'ноябрь 2026', maturing: false, incomplete: false };

    it('месяц-основа без продаж не подставляется', () => {
        expect(prefill({ ...base, qty: 0, check: null, unit_cost: '400.00' })).toBeNull();
        expect(prefill({ ...base, qty: 6, check: '1000.50', unit_cost: null })).toEqual({ qty: '6', check: '1000.50', cost: '' });
    });

    it('к каждому дню — показанный план, чтобы не затереть чужую правку', () => {
        const was = { qty: '5', check: '1000.00', cost: '400.00' };
        const body = saveDaysBody('2026-12', { ...was, check: '1 000,50' }, was, { '2026-12-01': '4', '2026-12-02': '' }, { '2026-12-01': '3', '2026-12-02': '2' });
        expect(body).toMatchObject({ qty: '5', was_qty: '5', check: '1 000,50', was_check: '1000.00' });
        expect(body.days).toEqual([{ date: '2026-12-01', qty: '4', was: '3' }, { date: '2026-12-02', qty: '', was: '2' }]);
    });
});

describe('сообщения', () => {
    it('повтор без изменений — не «сохранено»', () => {
        const none = { created: 0, changed: 0, deleted: 0 };
        expect(savedText('декабрь 2026', none)).toContain('Изменений по дням нет');
        expect(appliedText(none)).toBe('Изменений нет: план уже совпадает с файлом.');
        expect(savedText('декабрь 2026', { ...none, created: 1 })).toBe('План на декабрь 2026 сохранён: новых дней 1, изменённых 0, удалённых 0.');
        expect(filledText({ month_label: 'декабрь 2026', listings: 2, cells: 62 })).toBe('План на декабрь 2026 записан: листингов 2, записей «листинг × день» 62.');
    });
});

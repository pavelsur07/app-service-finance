import { describe, expect, it } from 'vitest';
import { articleUrl, movementsTab, readUrl, reportUrl, toSearch, withDate } from './reportUrl';

describe('адрес отчёта', () => {
    it('читает прежний параметр date и новые', () => {
        expect(readUrl('?date=2026-08-31')).toEqual({ date: '2026-08-31', compare: '', hideZero: false });
        expect(readUrl('?date=2026-08-31&compare=none&zero=hide')).toEqual({ date: '2026-08-31', compare: 'none', hideZero: true });
    });

    it('пишет только выбранное', () => {
        expect(toSearch(readUrl(''))).toBe('');
        expect(toSearch(readUrl('?zero=hide&date=2026-08-31'))).toBe('?date=2026-08-31&zero=hide');
    });

    it('скрытие нулей не уходит на сервер, неверная дата уходит как есть', () => {
        expect(reportUrl(readUrl('?date=2026-02-30&zero=hide'))).toBe('/api/balance/report?date=2026-02-30');
    });

    it('новая дата сохраняет «без сравнения» и более раннюю дату сравнения', () => {
        const url = { date: '2026-12-31', compare: '2026-09-30', hideZero: true };
        expect(withDate(url, '2026-10-31').compare).toBe('2026-09-30');
        expect(withDate(url, '2026-09-30').compare).toBe('');
        expect(withDate({ ...url, compare: 'none' }, '2026-01-01').compare).toBe('none');
    });

    it('вкладка «Движения» — со дня после даты сравнения', () => {
        expect(movementsTab('', '')).toBeNull();
        expect(movementsTab('2026-12-15', '2026-12-15')).toBeNull();
        expect(movementsTab('2026-12-15', '2026-02-30')).toBeNull();
        expect(movementsTab('2026-12-15', '2026-09-30')).toBe('?from=2026-10-01&to=2026-12-15');
        expect(movementsTab('2026-01-10', 'none')).toBe('?from=2026-01-01&to=2026-01-10');
    });

    it('карточка статьи — за период отчёта', () => {
        const compare = { date: '2026-11-30', started: true, asset: '0', passive: '0' };
        expect(articleUrl('a', { date: '2026-12-31', compare })).toBe('/balance/articles/a/card?from=2026-12-01&to=2026-12-31');
        expect(articleUrl('a', { date: '2026-12-31', compare: { ...compare, date: '2026-09-30' } })).toBe('/balance/articles/a/card?from=2026-10-01&to=2026-12-31');
        expect(articleUrl('a', { date: '2026-12-15', compare: null })).toBe('/balance/articles/a/card?from=2026-12-01&to=2026-12-15');
    });
});

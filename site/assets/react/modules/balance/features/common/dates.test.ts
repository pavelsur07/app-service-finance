import { describe, expect, it } from 'vitest';
import { isDate, monthStart, nextDay, previousDay, previousMonthEnd, previousQuarterEnd, yearStart } from './dates';

describe('даты баланса', () => {
    it('соседний день переходит через границы месяца, года и 29 февраля', () => {
        expect(nextDay('2026-11-30')).toBe('2026-12-01');
        expect(nextDay('2026-12-31')).toBe('2027-01-01');
        expect(nextDay('2028-02-28')).toBe('2028-02-29');
        expect(previousDay('2026-01-01')).toBe('2025-12-31');
    });

    it('конец прошлого месяца', () => {
        expect(previousMonthEnd('2026-12-31')).toBe('2026-11-30');
        expect(previousMonthEnd('2026-03-31')).toBe('2026-02-28');
        expect(previousMonthEnd('2026-01-01')).toBe('2025-12-31');
    });

    it.each([
        ['2026-01-01', '2025-12-31'],
        ['2026-03-31', '2025-12-31'],
        ['2026-04-01', '2026-03-31'],
        ['2026-09-30', '2026-06-30'],
        ['2026-12-31', '2026-09-30'],
    ])('конец квартала перед %s — %s', (date, expected) => expect(previousQuarterEnd(date)).toBe(expected));

    it('начало месяца и года', () => {
        expect(monthStart('2026-12-31')).toBe('2026-12-01');
        expect(yearStart('2026-12-31')).toBe('2026-01-01');
    });

    it('несуществующая дата — не дата', () => {
        expect(isDate('2026-02-28')).toBe(true);
        expect(['2026-02-30', '2026-13-01', '', '31.12.2026', '0026-01-01'].some(isDate)).toBe(false);
    });
});

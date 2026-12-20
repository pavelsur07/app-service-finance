import { describe, expect, it } from 'vitest';
import { monthEnd, moveWeekend, selection } from './monthFill';

describe('Заполнить месяц', () => {
    it('не выходит за границы месяца', () => {
        expect(monthEnd('2028-02')).toBe('2028-02-29');
        expect(moveWeekend('2026-12-26')).toBe('2026-12-28');
        expect(moveWeekend('2027-01-31')).toBe('2027-01-31');
    });
    it('отправляет только отмеченные свободные платежи с явными полями', () => {
        const row = {
            key: 'a',
            selected: true,
            blocked: null,
            date: '2027-01-01',
            amount: '10,50',
            account: null,
            party: 'Аренда',
        };
        expect(
            selection([
                row,
                { ...row, selected: false },
                { ...row, blocked: { reason: 'Есть повтор', date: row.date, id: null } },
            ]),
        ).toEqual([{ key: 'a', date: row.date, amount: '10.50', account: null }]);
    });
});

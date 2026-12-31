import { describe, expect, it } from 'vitest';
import { periodError } from './PeriodPill';
import { balanceLabels, cardUrl, periodLabel, periods } from './periods';

const ranges = (today: string): string[] => periods(today).map(({ from, to }) => `${from}..${to}`);

describe('период', () => {
    it('быстрые периоды — внутри, в начале и в конце месяца, квартала и года', () => {
        expect(ranges('2026-12-31')).toEqual(['2026-12-01..2026-12-31', '2026-11-01..2026-11-30', '2026-10-01..2026-12-31', '2026-01-01..2026-12-31']);
        expect(ranges('2026-01-01')).toEqual(['2026-01-01..2026-01-01', '2025-12-01..2025-12-31', '2026-01-01..2026-01-01', '2026-01-01..2026-01-01']);
        expect(ranges('2026-04-01')).toEqual(['2026-04-01..2026-04-01', '2026-03-01..2026-03-31', '2026-04-01..2026-04-01', '2026-01-01..2026-04-01']);
        expect(ranges('2028-03-31')[1]).toBe('2028-02-01..2028-02-29');
    });

    it('подпись: готовый период — с названием, свой — двумя датами', () => {
        expect(periodLabel({ from: '2026-12-01', to: '2026-12-31' }, '2026-12-31')).toBe('Этот месяц: 01.12 – 31.12.2026');
        expect(periodLabel({ from: '2026-12-05', to: '2026-12-20' }, '2026-12-31')).toBe('05.12.2026 – 20.12.2026');
        expect(periodLabel({ from: '2026-01-01', to: '2026-01-10' }, '2026-01-10')).toBe('Этот месяц: 01.01 – 10.01.2026');
    });

    it('свои даты: обе, по порядку, не позже сегодняшней', () => {
        const error = (from: string, to: string): string | null => periodError({ from, to }, '2026-12-31');
        expect(error('', '2026-12-01')).toBe('Укажите обе даты.');
        expect(error('2026-02-30', '2026-12-01')).toBe('Укажите обе даты.');
        expect(error('2026-12-02', '2026-12-01')).toBe('Начало позже окончания.');
        expect(error('2026-12-01', '2027-01-01')).toBe('Дата не позже сегодняшней.');
        expect(error('2026-12-31', '2026-12-31')).toBeNull();
    });

    it('остатки одного дня подписаны по-разному', () => {
        expect(balanceLabels('2026-09-01', '2026-09-30')).toEqual(['На 01.09.2026', 'На 30.09.2026']);
        expect(balanceLabels('2026-09-01', '2026-09-01')).toEqual(['На начало дня', 'На конец дня']);
    });

    it('ссылка на карточку держит период и направление', () => {
        expect(cardUrl('accounts', 'a', { from: '2026-12-01', to: '2026-12-31' }, 'increase')).toBe('/balance/accounts/a/card?from=2026-12-01&to=2026-12-31&direction=increase');
        expect(cardUrl('articles', 'b', { from: '2026-12-01', to: '2026-12-31' })).toBe('/balance/articles/b/card?from=2026-12-01&to=2026-12-31');
    });
});

import { describe, expect, it } from 'vitest';
import { presets, series, selection, gapNote, operationsHref, periodSearch, readPeriod, recalcPeriod } from './accountBalances';

const fallback = { from: '2026-12-01', to: '2026-12-20' };

describe('readPeriod', () => {
    it('берёт период из адреса', () => {
        expect(readPeriod('?from=2026-01-01&to=2026-01-31', fallback)).toEqual({ from: '2026-01-01', to: '2026-01-31' });
        expect(readPeriod(periodSearch(fallback), { from: '', to: '' })).toEqual(fallback);
    });

    it('без параметров и с неверной датой — граница по умолчанию', () => {
        expect(readPeriod('', fallback)).toEqual(fallback);
        expect(readPeriod('?from=2026-02-31&to=2026-12-10', fallback)).toEqual({ from: '2026-12-01', to: '2026-12-10' });
        expect(readPeriod('?from=вчера&to=', fallback)).toEqual(fallback);
    });

    it('перепутанные границы ставит по порядку', () => {
        expect(readPeriod('?from=2026-03-31&to=2026-03-01', fallback)).toEqual({ from: '2026-03-01', to: '2026-03-31' });
    });
});

it('operationsHref: фильтры списка операций — счёт и тот же период', () => {
    expect(operationsHref('a1', fallback)).toBe('/finance/cash-transactions/?dateFrom=2026-12-01&dateTo=2026-12-20&accountId=a1');
});

describe('gapNote', () => {
    it('расхождение с операциями предлагает пересчёт', () => {
        expect(gapNote({ reason: 'mismatch', amount: '-70.5', opening_date: null }, 'RUB')).toEqual({
            text: 'Не сходится с операциями на −70,50 ₽',
            recalculable: true,
        });
    });

    it('начальный остаток внутри периода — пояснение без пересчёта', () => {
        expect(gapNote({ reason: 'initial_balance', amount: '500.00', opening_date: '2026-12-10' }, 'USD')).toEqual({
            text: 'Начальный остаток 500,00 $ введён 10.12.2026',
            recalculable: false,
        });
        expect(gapNote({ reason: 'before_opening', amount: '460.00', opening_date: '2026-12-10' }, 'RUB').recalculable).toBe(false);
    });
});

describe('recalcPeriod', () => {
    const january = { from: '2026-01-01', to: '2026-01-31' };

    it('обычный пересчёт — с предложенной сервером даты', () => {
        expect(recalcPeriod(fallback, '2026-01-01', false)).toEqual({ from: '2026-01-01', to: '2026-12-20' });
        expect(recalcPeriod(january, '2026-01-15', false)).toEqual({ from: '2026-01-15', to: '2026-01-31' });
    });

    it('исправление строки накрывает весь период отчёта', () => {
        expect(recalcPeriod(january, '2026-01-15', true)).toEqual(january);
        expect(recalcPeriod(fallback, '2026-01-01', true)).toEqual({ from: '2026-01-01', to: '2026-12-20' });
    });

    it('закрытый период позже отчёта не даёт перевёрнутых границ', () => {
        expect(recalcPeriod(january, '2026-03-01', false)).toEqual(january);
    });
});

it('берёт границы года и квартала по дате сервера', () => {
    const periods = presets('2027-01-02');
    expect(periods.map((p) => p.label)).toEqual(['Этот месяц', 'Прошлый месяц', 'Квартал', 'С начала года']);
    expect(periods[1]?.from).toBe('2026-12-01');
    expect(periods[3]?.to).toBe('2027-01-02');
    expect(selection('?currency=USD&show=1')).toEqual({ currency: 'USD', show: true });
});
it('строит линию для одного дня и отрицательных остатков', () => {
    expect(series([], '0.00')).toBeNull();
    expect(series([{ date: '2027-01-01', closing: '-10.00' }], '0.00')?.path).not.toContain('NaN');
    const chart = series(
        [
            { date: '2027-01-01', closing: '2.00' },
            { date: '2027-01-02', closing: '-2.00' },
        ],
        '1.00',
    );
    expect(chart?.min.closing).toBe('-2.00');
    expect(chart?.safe).not.toBeNull();
});
it('различает копейки больших дневных остатков в подписях и на графике', () => {
    const days = [
        { date: '2027-01-01', closing: '1000000000000000.00' },
        { date: '2027-01-02', closing: '1000000000000000.01' },
    ];
    const chart = series(days, '0.00');
    expect(chart?.min).toEqual(days[0]);
    expect(chart?.max).toEqual(days[1]);
    expect(chart?.minY).toBe(110);
});
